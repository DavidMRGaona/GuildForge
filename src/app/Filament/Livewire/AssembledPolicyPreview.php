<?php

declare(strict_types=1);

namespace App\Filament\Livewire;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\Services\AppliedPolicyReviewInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\SharedPolicyAssemblyInterface;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Impersonation\ReadsOnly;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Filament\Support\LegalPolicy\AssembledPolicyPanel;
use App\Infrastructure\Legal\Policy\PolicyAssemblyOutput;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Isolate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Throwable;

/**
 * The assembled privacy policy inside the page of the legal texts, only to read (core#1286). Putting it together takes
 * a while, and a page does one request at a time: a component of its own, with requests of its own, leaves the page free
 * to type, change the mode and save meanwhile. It saves nothing. The page learns what came out by its fingerprint and
 * takes it from the server (LegalPagesSettings::takeAssembly()), never from the browser.
 */
#[Isolate]
final class AssembledPolicyPreview extends Component
{
    use ChecksPermissions;

    /** What the page says when it put the policy together itself, or when what is stored has changed */
    public const string CHANGED = 'assembled-policy-changed';

    /** @var array<string, mixed>|null as PolicyAssemblyOutput writes it. Null until the panel is seen, or when it failed */
    #[Locked]
    public ?array $assembly = null;

    #[Locked]
    public bool $failed = false;

    /** Somebody else is putting it together: it is asked for again in a moment */
    #[Locked]
    public bool $busy = false;

    public function boot(): void
    {
        abort_unless(self::userCan('pages.manage'), 403);
    }

    /**
     * Asked by the panel itself the first time it is in sight, and while somebody else is at it.
     */
    #[ReadsOnly]
    public function assemble(): void
    {
        $this->ask();
    }

    #[ReadsOnly]
    public function assembleAgain(): void
    {
        $this->ask(again: true);
    }

    /**
     * Draws what is stored again and, when the page put the policy together, what came out.
     */
    #[On(self::CHANGED)]
    #[ReadsOnly]
    public function pageChanged(?string $fingerprint = null, bool $failed = false): void
    {
        if ($failed) {
            $this->keep(null);
        } elseif ($fingerprint !== null) {
            $assembly = app(SharedPolicyAssemblyInterface::class)->find($fingerprint);

            if ($assembly instanceof PolicyAssemblyDTO) {
                $this->keep($assembly);
            }
        }
    }

    public function render(AssembledPolicyPanel $panel, LegalTextStoreInterface $texts): View
    {
        $assembly = $this->assembly === null ? null : PolicyAssemblyOutput::fromArray($this->assembly);

        $data = $panel->data($texts->privacyPolicy(), $assembly, $this->failed);
        $review = $panel->review($assembly);

        return view('filament.pages.settings.assembled-policy', [
            ...$data,
            // What is new since the policy was applied is said in the notice, and only there
            'gaps' => array_values(array_filter($data['gaps'], static fn (array $gap): bool => ! in_array($gap, $review['changes'], true))),
            'review' => $review,
            'busy' => $this->busy,
        ]);
    }

    private function ask(bool $again = false): void
    {
        $review = app(AppliedPolicyReviewInterface::class);
        $applied = $review->applied();
        $answer = app(SharedPolicyAssemblyInterface::class)->get($again);
        $this->readSessionAgain();

        if ($answer->busy) {
            $this->busy = true;

            return;
        }

        $this->keep($answer->assembly);

        if ($applied !== null && $answer->assembly instanceof PolicyAssemblyDTO) {
            // What the daily check would find, already at hand: the menu tells it from now on (core#1287)
            try {
                $review->note($applied, $answer->assembly);
                $this->dispatch(LegalPagesSettings::REDRAW_MENU);
            } catch (Throwable $exception) {
                // The policy is put together all the same, and the daily check comes later
                Log::warning('What a check of the applied privacy policy found could not be noted', ['exception' => $exception::class]);
            }
        }

        $this->dispatch(LegalPagesSettings::ASSEMBLED, fingerprint: $answer->assembly?->fingerprint())->to(LegalPagesSettings::class);
    }

    private function keep(?PolicyAssemblyDTO $assembly): void
    {
        $this->assembly = $assembly instanceof PolicyAssemblyDTO ? PolicyAssemblyOutput::toArray($assembly) : null;
        $this->failed = ! $assembly instanceof PolicyAssemblyDTO;
        $this->busy = false;
    }

    /**
     * The whole session is written when a request ends, as it was read when it began. This one may have begun half a
     * minute ago, and the page went on: without reading it again it would undo what other requests kept meanwhile (a
     * notice, a session that was closed).
     */
    private function readSessionAgain(): void
    {
        $session = session()->driver();

        if ($session->isStarted()) {
            $session->forget(array_keys($session->all()));
            $session->start();
        }
    }
}
