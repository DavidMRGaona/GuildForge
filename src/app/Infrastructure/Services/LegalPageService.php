<?php

declare(strict_types=1);

namespace App\Infrastructure\Services;

use App\Application\DTOs\Response\LegalPageResponseDTO;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\RetentionLabelsInterface;
use App\Application\Legal\Services\SiteLabelsInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Infrastructure\Legal\EmptyEntityLines;
use App\Infrastructure\Legal\LabelFailures;
use App\Infrastructure\Support\SanitizesHtml;
use Throwable;

final readonly class LegalPageService implements LegalPageServiceInterface, LegalTextRendererInterface
{
    use SanitizesHtml;

    /**
     * @var array<string, array{prefix: string, title_key: string}>
     */
    public const array LEGAL_PAGES = [
        'politica-de-privacidad' => ['prefix' => 'legal_privacy_', 'title_key' => 'legal.privacy_policy'],
        'aviso-legal' => ['prefix' => 'legal_notice_', 'title_key' => 'legal.legal_notice'],
        'politica-de-cookies' => ['prefix' => 'legal_cookies_', 'title_key' => 'legal.cookie_policy'],
        'terminos-y-condiciones' => ['prefix' => 'legal_terms_', 'title_key' => 'legal.terms_and_conditions'],
    ];

    public function __construct(
        private SettingsServiceInterface $settings,
        private RetentionLabelsInterface $retentionLabels,
        private SiteLabelsInterface $siteLabels,
    ) {}

    public function getPublishedPage(string $slug): ?LegalPageResponseDTO
    {
        $page = self::LEGAL_PAGES[$slug] ?? null;

        if ($page === null) {
            return null;
        }

        $prefix = $page['prefix'];
        $published = (string) $this->settings->get($prefix.'published', '');

        if (! $this->isPagePublished($published)) {
            return null;
        }

        return new LegalPageResponseDTO(
            title: __($page['title_key']),
            content: $this->render((string) $this->settings->get($prefix.'content', '')),
            lastUpdated: null,
        );
    }

    public function render(string $content): string
    {
        // The labels first: their text is escaped, and an entity value that happens to look like a
        // label is never filled in by them
        $content = $this->retentionLabels->resolve($content);
        $content = $this->siteLabels->resolve($content);
        $content = $this->replacePlaceholders($content);

        return $this->sanitizeHtml($content);
    }

    public function renderReadable(string $content): string
    {
        $failures = LabelFailures::count();

        try {
            $html = $this->render($content);
        } catch (Throwable $exception) {
            // A label that failed with an SQL error can leave the transaction aborted, so what the render reads after it
            // fails too: that is the label's failure, not another one
            if (LabelFailures::count() > $failures) {
                throw LegalHistoryNotWritableException::unreadable();
            }

            throw $exception;
        }

        if (LabelFailures::count() > $failures) {
            throw LegalHistoryNotWritableException::unreadable();
        }

        return $html;
    }

    public function isValidSlug(string $slug): bool
    {
        return isset(self::LEGAL_PAGES[$slug]);
    }

    public function getPublishedTitles(): array
    {
        $titles = [];

        foreach (self::LEGAL_PAGES as $slug => $page) {
            if ($this->isPagePublished((string) $this->settings->get($page['prefix'].'published', ''))) {
                $titles[$slug] = __($page['title_key']);
            }
        }

        return $titles;
    }

    private function isPagePublished(string $value): bool
    {
        return $value === '1' || $value === 'true';
    }

    /**
     * Without a data protection contact (a small association may have none) the general address answers,
     * and with no address at all a phrase that still reads well.
     */
    private function dataProtectionEmail(): string
    {
        $dpo = trim((string) $this->settings->get('legal_entity_dpo_email', ''));

        if ($dpo !== '') {
            return $dpo;
        }

        $general = trim((string) $this->settings->get('legal_entity_email', ''));

        return $general !== '' ? $general : (string) __('legal.contact_fallback');
    }

    /**
     * «{{email}} o {{email_dpo}}» (the default cookie policy) would say the same address twice
     * when there is no data protection contact, and an empty one when there is no general address.
     */
    private function mergeRepeatedAddress(string $content): string
    {
        $general = trim((string) $this->settings->get('legal_entity_email', ''));
        $dpo = trim((string) $this->settings->get('legal_entity_dpo_email', ''));

        // Without a general address only the data protection one (or the fallback phrase) is left to say
        if ($general === '') {
            return str_replace('{{email}} o {{email_dpo}}', '{{email_dpo}}', $content);
        }

        if ($dpo === '' || strcasecmp($general, $dpo) === 0) {
            return str_replace('{{email}} o {{email_dpo}}', '{{email}}', $content);
        }

        return $content;
    }

    /**
     * A line that only gives a datum nobody filled in goes whole (core#1307). In a sentence the address
     * falls back to a phrase that still reads well; the rest is left blank, as written.
     */
    private function replacePlaceholders(string $content): string
    {
        $content = $this->mergeRepeatedAddress($content);

        $values = [
            '{{nombre}}' => (string) $this->settings->get('legal_entity_name', ''),
            '{{cif}}' => (string) $this->settings->get('legal_entity_cif', ''),
            '{{direccion}}' => (string) $this->settings->get('legal_entity_address', ''),
            '{{email}}' => (string) $this->settings->get('legal_entity_email', ''),
            '{{telefono}}' => (string) $this->settings->get('legal_entity_phone', ''),
            // Without a data protection contact (a small association may have none) the general address answers
            '{{email_dpo}}' => $this->dataProtectionEmail(),
            '{{registro}}' => (string) $this->settings->get('legal_entity_registry', ''),
            '{{dominio}}' => (string) $this->settings->get('legal_entity_domain', ''),
        ];

        $empty = array_keys(array_filter($values, static fn (string $value): bool => trim($value) === ''));
        $content = (new EmptyEntityLines)->remove($content, $empty);

        if (in_array('{{email}}', $empty, true)) {
            $values['{{email}}'] = (string) __('legal.contact_fallback');
        }

        return str_replace(array_keys($values), array_values($values), $content);
    }
}
