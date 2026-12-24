<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

use App\Application\AccountDeletion\DTOs\DataToReviewDTO;
use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Filament\Pages\PersonalDataPage;
use App\Filament\Resources\UserResource;
use Closure;
use DateTimeImmutable;

/**
 * Accounts the administration deactivated long ago and that are about to be anonymized, while it can still
 * keep any (core#1265), and what went wrong with the ones whose day came. Never whose they are: it leads to
 * the list of users, which says so to whoever may see it.
 */
final class DeactivatedAccountsNotification extends AccountsRunNotification
{
    /** @var (Closure(): void)|null null in the queue, which cannot keep it */
    private ?Closure $onDelivered = null;

    /**
     * @param  int  $upcoming  about to be anonymized
     * @param  string|null  $firstErasesAt  ISO 8601 instant the first of them may be anonymized from; null with none
     * @param  ModulesLeftOutDTO  $wouldStay  modules that would not follow then, as the panel names them
     * @param  int  $failed  could not be anonymized
     * @param  list<string>  $sources  personal data sources (or modules) that stopped them; empty when it was something else
     * @param  int  $leavingData  anonymized, but with data left in some module, or to be reviewed
     * @param  ModulesLeftOutDTO  $stayed  the modules that did not follow, as the panel names them
     * @param  list<DataToReviewDTO>  $toReview  what somebody has to look into
     */
    public function __construct(
        public readonly int $upcoming,
        public readonly ?string $firstErasesAt,
        public readonly ModulesLeftOutDTO $wouldStay,
        public readonly int $failed,
        public readonly array $sources,
        public readonly int $leavingData,
        public readonly ModulesLeftOutDTO $stayed,
        public readonly array $toReview = [],
    ) {}

    /**
     * One to send at once, never queued, that says when it was delivered.
     *
     * @param  Closure(): void  $onDelivered
     */
    public function telling(Closure $onDelivered): self
    {
        $notification = clone $this;
        $notification->onDelivered = $onDelivered;

        return $notification;
    }

    /** Laravel calls it once the channel has answered: no answer means that nothing was delivered */
    public function afterSending(object $notifiable, string $channel, mixed $response): void
    {
        if ($response !== null && $this->onDelivered instanceof Closure) {
            ($this->onDelivered)();
        }
    }

    protected function type(): string
    {
        return 'deactivated_accounts';
    }

    protected function accounts(): int
    {
        return $this->upcoming + $this->failed + $this->leavingData;
    }

    protected function text(string $line): string
    {
        return parent::text($line === 'subject' && $this->upcoming > 0 ? 'upcoming_subject' : $line);
    }

    protected function factsWithWhatToDo(): array
    {
        $date = $this->firstErasesAt === null ? '' : app(TimezoneServiceInterface::class)->format(new DateTimeImmutable($this->firstErasesAt), 'd/m/Y');
        $failed = $this->sources === [] ? 'failed' : 'failed_sources';
        $review = $this->aboutDataToReview($this->toReview);

        return [
            ...($this->upcoming === 0 ? [] : [
                $this->pair('upcoming', $this->upcoming, ['date' => $date]),
                ...$this->aboutModules(self::MODULES_TO_BE_LEFT_OUT, $this->wouldStay),
            ]),
            ...($this->failed === 0 ? [] : [$this->pair($failed, $this->failed, ['sources' => implode(', ', $this->sources)])]),
            ...($this->leavingData === 0 ? [] : [
                $this->pair('leaving_data', $this->leavingData),
                ...$this->aboutModules(self::MODULES_LEFT_OUT, $this->stayed),
                ...($review === null ? [] : [$review]),
            ]),
        ];
    }

    protected function action(): string
    {
        return match (true) {
            $this->upcoming > 0 => 'account_deletion.notices.deactivated_accounts.action',
            $this->isOnlyToReview() => 'account_deletion.notices.data_action',
            default => parent::action(),
        };
    }

    /** What has a day comes first: which accounts they are */
    protected function path(): string
    {
        return match (true) {
            $this->upcoming > 0 => UserResource::aboutToBeAnonymizedUrl(),
            $this->isOnlyToReview() => PersonalDataPage::getUrl(isAbsolute: false),
            default => parent::path(),
        };
    }

    /** Nothing to put right on the modules page */
    private function isOnlyToReview(): bool
    {
        return $this->sources === [] && $this->toReview !== [] && $this->stayed->isEmpty();
    }

    protected function isAboutModules(): bool
    {
        return $this->sources !== [] || $this->leavingData > 0;
    }
}
