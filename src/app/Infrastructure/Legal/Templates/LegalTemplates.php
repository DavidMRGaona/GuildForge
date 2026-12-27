<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Templates;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\LegalTemplateStatusDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTemplatesInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\LegalTemplateRefusal;
use App\Domain\Legal\Enums\LegalTemplateState;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Exceptions\LegalTextChangedMeanwhileException;
use App\Domain\Legal\Exceptions\LegalTextNotReadableException;
use App\Domain\Legal\Text\LegalTextFingerprint;
use App\Infrastructure\Search\Observers\RefreshPageSearchDocumentsObserver;
use App\Infrastructure\Services\LegalPageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * See LegalTemplatesInterface. Two settings per page say what the words of the text do not: the version it came from
 * (`legal_<page>_template_version`, for a text changed by hand) and the one put aside (`legal_<page>_template_kept`).
 */
final readonly class LegalTemplates implements LegalTemplatesInterface
{
    private const string FROM = 'template_version';

    private const string KEPT = 'template_kept';

    public function __construct(
        private LegalTextStoreInterface $store,
        private LegalTextRendererInterface $renderer,
        private LegalPageVersionsInterface $versions,
        private SettingsServiceInterface $settings,
        private ImpersonationContextInterface $impersonation,
        private RefreshPageSearchDocumentsObserver $search,
    ) {}

    public function pages(): array
    {
        return LegalTemplateCatalog::pages();
    }

    public function content(string $page): ?string
    {
        return LegalTemplateCatalog::content($page);
    }

    public function status(string $page): ?LegalTemplateStatusDTO
    {
        if (LegalTemplateCatalog::content($page) === null) {
            return null;
        }

        return $this->statusOf($page, fn (string $key): string => (string) $this->settings->getStored($this->key($page, $key), ''));
    }

    public function notices(): int
    {
        return count(array_filter(
            $this->pages(),
            fn (string $page): bool => $this->statusOf($page, fn (string $key): string => (string) $this->settings->get($this->key($page, $key), ''))->hasNotice(),
        ));
    }

    public function apply(string $page, int $seenVersion, string $seenText, bool $accepted, ?string $actorId): ?LegalTemplateRefusal
    {
        $refusal = $this->refusal($page, $seenVersion) ?? ($accepted ? null : LegalTemplateRefusal::NotAccepted);

        if ($refusal instanceof LegalTemplateRefusal) {
            return $refusal;
        }

        // One refresh of the search document, and after the commit
        $this->search->hold();

        try {
            DB::transaction(fn () => $this->replace($page, $seenText, $actorId));
        } finally {
            $this->search->release();
        }

        // Who applied it is in the history; here only that it happened
        Log::info('The template of a legal page was applied', ['actor_id' => $actorId, 'page' => $page, 'version' => $seenVersion]);

        return null;
    }

    public function keepOwnText(string $page, int $seenVersion, string $seenText, ?string $actorId): ?LegalTemplateRefusal
    {
        $refusal = $this->refusal($page, $seenVersion);

        if ($refusal instanceof LegalTemplateRefusal) {
            return $refusal;
        }

        DB::transaction(function () use ($page, $seenText, $seenVersion): void {
            $this->unchangedSince($page, $seenText);
            $this->settings->set($this->key($page, self::KEPT), (string) $seenVersion);
        });

        Log::info('The own text of a legal page was kept over its template', ['actor_id' => $actorId, 'page' => $page, 'version' => $seenVersion]);

        return null;
    }

    public function noteSaved(string $page, string $before, string $after, ?int $offered = null, bool $restored = false): void
    {
        if (LegalTemplateCatalog::content($page) === null) {
            return;
        }

        $version = match (true) {
            LegalTextFingerprint::blank($after) => null,
            default => LegalTemplateCatalog::versionOf($page, $after)
                ?? $offered
                ?? ($restored || LegalTextFingerprint::blank($before) ? null : LegalTemplateCatalog::versionOf($page, $before) ?? $this->noted($page)),
        };

        $this->settings->set($this->key($page, self::FROM), (string) $version);
    }

    private function replace(string $page, string $seenText, ?string $actorId): void
    {
        $before = $this->unchangedSince($page, $seenText);
        $shownBefore = $this->renderer->renderReadableOrNull($before->content);
        $template = (string) LegalTemplateCatalog::content($page);

        $this->settings->set($this->key($page, 'content'), $template);
        $this->settings->set($this->key($page, self::FROM), (string) LegalTemplateCatalog::version($page));
        $this->settings->set($this->key($page, self::KEPT), '');

        $shownAfter = $this->renderer->renderReadableOrNull($template);

        if ($shownAfter === null) {
            throw new LegalTextNotReadableException([$page]);
        }

        $was = new LegalPageSnapshotDTO($before->content, $before->published, $shownBefore);

        // The text it replaces first, or the history would seem to say that it came back
        $this->versions->keepReplaced($page, $was, $actorId, $shownBefore !== null);
        $this->versions->recordChange(
            $page,
            $shownBefore === null ? null : $was,
            new LegalPageSnapshotDTO($template, $before->published, $shownAfter),
            $actorId,
            LegalVersionReason::TemplateApplied,
        );
        // Nothing is recorded when the page goes on showing the same with other words written (a label and its datum)
        $this->versions->keepReplaced($page, new LegalPageSnapshotDTO($before->content, $before->published), $actorId);
    }

    /**
     * The page as it is stored, with its rows locked until the end of the transaction.
     *
     * @throws LegalTextChangedMeanwhileException
     */
    private function unchangedSince(string $page, string $seenText): LegalPageSnapshotDTO
    {
        $text = $this->store->readForSave()[$page];

        return hash_equals($text->fingerprint(), $seenText) ? $text : throw new LegalTextChangedMeanwhileException;
    }

    /**
     * @throws LegalHistoryNotWritableException
     */
    private function refusal(string $page, int $seenVersion): ?LegalTemplateRefusal
    {
        if ($this->impersonation->isActive()) {
            throw LegalHistoryNotWritableException::impersonating();
        }

        return $seenVersion === 0 || LegalTemplateCatalog::version($page) !== $seenVersion ? LegalTemplateRefusal::TemplateChanged : null;
    }

    /**
     * @param  callable(string): string  $read  a setting of the page
     */
    private function statusOf(string $page, callable $read): LegalTemplateStatusDTO
    {
        $current = LegalTemplateCatalog::version($page);
        $text = $read('content');
        $says = LegalTemplateCatalog::versionOf($page, $text);
        $from = $this->number($read(self::FROM));

        return new LegalTemplateStatusDTO(
            match (true) {
                LegalTextFingerprint::blank($text) => LegalTemplateState::NoText,
                $says === $current => LegalTemplateState::Current,
                $says !== null => LegalTemplateState::Older,
                $from === null => LegalTemplateState::Unknown,
                $from >= $current => LegalTemplateState::CurrentEdited,
                default => LegalTemplateState::OlderEdited,
            },
            $current,
            $this->number($read(self::KEPT)) === $current,
        );
    }

    private function noted(string $page): ?int
    {
        return $this->number((string) $this->settings->getStored($this->key($page, self::FROM), ''));
    }

    private function number(string $stored): ?int
    {
        return ctype_digit($stored) && (int) $stored > 0 ? (int) $stored : null;
    }

    private function key(string $page, string $name): string
    {
        return LegalPageService::LEGAL_PAGES[$page]['prefix'].$name;
    }
}
