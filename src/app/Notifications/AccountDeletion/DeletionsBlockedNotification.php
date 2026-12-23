<?php

declare(strict_types=1);

namespace App\Notifications\AccountDeletion;

use App\Filament\Pages\Settings\PrivacySettings;

/**
 * Somebody could not even ask for their account to be deleted (core#1057): a personal data source fails,
 * perhaps only with their data, or the grace period cannot be read, and then nobody can. Once a day per cause.
 */
final class DeletionsBlockedNotification extends AccountDeletionsNotification
{
    /**
     * @param  list<string>  $sources  personal data sources (or modules) that fail; empty when it is the grace period
     */
    public function __construct(
        public readonly array $sources,
    ) {}

    protected function type(): string
    {
        return $this->sources === [] ? 'blocked_period' : 'blocked_sources';
    }

    protected function accounts(): int
    {
        return 1;
    }

    protected function values(): array
    {
        return ['sources' => implode(', ', $this->sources)];
    }

    protected function action(): string
    {
        return $this->sources === [] ? 'account_deletion.notices.privacy_action' : parent::action();
    }

    protected function path(): string
    {
        return $this->sources === [] ? PrivacySettings::getUrl(isAbsolute: false) : parent::path();
    }
}
