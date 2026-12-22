<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal;

use App\Application\Legal\DTOs\TemplateDiffDTO;
use App\Application\Legal\Services\PrivacyPolicyTemplateInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\TemplateDiffOutcome;
use Throwable;

final readonly class PrivacyPolicyTemplateService implements PrivacyPolicyTemplateInterface
{
    public const string CONTENT_KEY = 'legal_privacy_content';

    /** The version the saved text is based on; absent on sites that saved theirs before versions existed */
    public const string VERSION_KEY = 'legal_privacy_template_version';

    /** The last version whose notice was dismissed with «Mantener mi texto» */
    public const string DISMISSED_KEY = 'legal_privacy_template_dismissed';

    /** Longest text compared, in bytes of HTML, and most lines either side may have */
    public const int MAX_BYTES = 200_000;

    public const int MAX_LINES = 1_000;

    public function __construct(private SettingsServiceInterface $settings) {}

    public function currentVersion(): int
    {
        return PrivacyPolicyTemplate::VERSION;
    }

    public function content(): string
    {
        return PrivacyPolicyTemplate::content();
    }

    public function newerTemplateAvailable(): bool
    {
        try {
            $saved = $this->savedText();

            // Nothing saved: the form offers the template already. The very same text: nothing to decide
            if ($saved === null || trim($saved) === trim($this->content())) {
                return false;
            }

            $seen = max($this->version(self::VERSION_KEY), $this->version(self::DISMISSED_KEY));

            return $seen < $this->currentVersion();
        } catch (Throwable) {
            return false;
        }
    }

    public function dismissCurrentVersion(): void
    {
        $this->settings->set(self::DISMISSED_KEY, (string) $this->currentVersion());
    }

    public function markCurrentVersionApplied(): void
    {
        $this->settings->set(self::VERSION_KEY, (string) $this->currentVersion());
    }

    public function sameWordsAsTemplate(string $html): bool
    {
        return PlainTextLines::from($html) === PlainTextLines::from($this->content());
    }

    public function diffWithSavedText(): TemplateDiffDTO
    {
        $saved = $this->savedText();

        if ($saved === null) {
            return new TemplateDiffDTO(TemplateDiffOutcome::NoSavedText);
        }

        $template = $this->content();

        if (strlen($saved) > self::MAX_BYTES || strlen($template) > self::MAX_BYTES) {
            return new TemplateDiffDTO(TemplateDiffOutcome::TooLong);
        }

        $savedLines = PlainTextLines::from($saved);
        $templateLines = PlainTextLines::from($template);

        if (count($savedLines) > self::MAX_LINES || count($templateLines) > self::MAX_LINES) {
            return new TemplateDiffDTO(TemplateDiffOutcome::TooLong);
        }

        if ($savedLines === $templateLines) {
            return new TemplateDiffDTO($saved === $template ? TemplateDiffOutcome::Identical : TemplateDiffOutcome::FormattingOnly);
        }

        return new TemplateDiffDTO(TemplateDiffOutcome::Differences, LineDiff::compare($savedLines, $templateLines));
    }

    /**
     * The text the site saved, read from the table (never the cache, a decision is taken on it);
     * null when there is none.
     */
    private function savedText(): ?string
    {
        $saved = $this->settings->getStored(self::CONTENT_KEY);

        return is_string($saved) && trim($saved) !== '' ? $saved : null;
    }

    private function version(string $key): int
    {
        $value = $this->settings->getStored($key);

        return is_string($value) && ctype_digit($value) ? (int) $value : 0;
    }
}
