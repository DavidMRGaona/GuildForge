<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

use App\Application\AccountDeletion\DTOs\DataToReviewDTO;
use App\Filament\Pages\PersonalDataPage;

/**
 * Accounts were anonymized and some data was left (core#1057): modules that did not follow keep theirs, or
 * may keep some, and somebody has to review what no source could tell whose it was (core#1272).
 */
final class ModulesLeftOutNotification extends UncoveredModulesNotification
{
    /**
     * @param  int  $accounts  that left something, for whatever reason
     * @param  list<string>  $inactiveModules  as the panel names them
     * @param  list<string>  $undeclaredModules  as the panel names them
     * @param  list<string>  $uninstalledModules  as the panel named them
     * @param  list<DataToReviewDTO>  $toReview
     */
    public function __construct(
        int $accounts,
        array $inactiveModules,
        array $undeclaredModules,
        array $uninstalledModules,
        public readonly array $toReview = [],
    ) {
        parent::__construct($accounts, $inactiveModules, $undeclaredModules, $uninstalledModules);
    }

    protected function type(): string
    {
        return 'modules_left_out';
    }

    protected function facts(): array
    {
        $review = $this->aboutDataToReview($this->toReview);

        return [...parent::facts(), ...($review === null ? [] : [$review[0]])];
    }

    protected function whatToDo(): array
    {
        $review = $this->aboutDataToReview($this->toReview);

        return [...parent::whatToDo(), ...($review === null ? [] : [$review[1]])];
    }

    protected function action(): string
    {
        return $this->isOnlyToReview() ? 'account_deletion.notices.data_action' : parent::action();
    }

    protected function path(): string
    {
        return $this->isOnlyToReview() ? PersonalDataPage::getUrl(isAbsolute: false) : parent::path();
    }

    /** Nothing to put right on the modules page */
    private function isOnlyToReview(): bool
    {
        return $this->toReview !== [] && $this->inactiveModules === [] && $this->uninstalledModules === [] && $this->undeclaredModules === [];
    }
}
