<?php

declare(strict_types=1);

namespace App\Infrastructure\Services;

use App\Application\DTOs\Response\LegalPageResponseDTO;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PrivacyPolicyStateDTO;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\RetentionLabelsInterface;
use App\Application\Legal\Services\SiteLabelsInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Infrastructure\Legal\EmptyEntityLines;
use App\Infrastructure\Legal\LabelFailures;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Support\SanitizesHtml;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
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

        $current = $this->current($slug, $page['prefix']);

        if (! $current->published) {
            return null;
        }

        return new LegalPageResponseDTO(
            title: __($page['title_key']),
            content: $this->render($current->content, $current->kind),
            lastUpdated: null,
            language: $current->kind === LegalTextKind::Assembled ? PolicyAssemblyDTO::LANGUAGE : null,
        );
    }

    public function render(string $content, LegalTextKind $kind = LegalTextKind::Own): string
    {
        $locale = App::getLocale();

        if ($kind === LegalTextKind::Own || $locale === PolicyAssemblyDTO::LANGUAGE) {
            return $this->fill($content);
        }

        // An assembled policy is in Spanish whatever the site speaks, and so is what its labels say
        try {
            App::setLocale(PolicyAssemblyDTO::LANGUAGE);

            return $this->fill($content);
        } finally {
            App::setLocale($locale);
        }
    }

    private function fill(string $content): string
    {
        // The labels first: their text is escaped, and an entity value that happens to look like a
        // label is never filled in by them
        $content = $this->retentionLabels->resolve($content);
        $content = $this->siteLabels->resolve($content);
        $content = $this->replacePlaceholders($content);

        return $this->sanitizeHtml($content);
    }

    public function renderReadable(string $content, LegalTextKind $kind = LegalTextKind::Own): string
    {
        $failures = LabelFailures::count();

        try {
            $html = $this->render($content, $kind);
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

    public function renderReadableOrNull(string $content, LegalTextKind $kind = LegalTextKind::Own): ?string
    {
        // Drawn inside a savepoint that is always rolled back: a label that fails with an SQL error leaves PostgreSQL's
        // transaction aborted, and only going back to the savepoint lets the save go on. Drawing writes nothing
        DB::beginTransaction();

        try {
            return $this->renderReadable($content, $kind);
        } catch (LegalHistoryNotWritableException $exception) {
            if ($exception->reason !== 'unreadable') {
                throw $exception;
            }

            return null;
        } finally {
            DB::rollBack();
        }
    }

    public function isValidSlug(string $slug): bool
    {
        return isset(self::LEGAL_PAGES[$slug]);
    }

    public function getPublishedTitles(): array
    {
        $titles = [];

        foreach (self::LEGAL_PAGES as $slug => $page) {
            if ($this->current($slug, $page['prefix'])->published) {
                $titles[$slug] = __($page['title_key']);
            }
        }

        return $titles;
    }

    /**
     * The text of a page as it is stored, never one put together now. The privacy policy, as its mode says.
     */
    private function current(string $slug, string $prefix): LegalPageSnapshotDTO
    {
        if ($slug === PrivacyPolicyKeys::SLUG) {
            return PrivacyPolicyStateDTO::fromStored(
                $this->stored(PrivacyPolicyKeys::MODE),
                $this->stored(PrivacyPolicyKeys::OWN_TEXT),
                $this->stored(PrivacyPolicyKeys::APPLIED_TEXT),
                $this->stored(PrivacyPolicyKeys::ADDENDUM),
                $this->stored(PrivacyPolicyKeys::PUBLISHED),
            )->inForce();
        }

        return new LegalPageSnapshotDTO($this->stored($prefix.'content'), in_array($this->stored($prefix.'published'), ['1', 'true'], true));
    }

    private function stored(string $key): string
    {
        return (string) $this->settings->get($key, '');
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

        // A datum that ends in a full stop («S.L.») brings the one of the sentence with it
        foreach ($values as $label => $value) {
            if (str_ends_with($value, '.')) {
                $content = preg_replace('/'.preg_quote($label, '/').'\.(?!\.)/', $label, $content) ?? $content;
            }
        }

        return str_replace(array_keys($values), array_values($values), $content);
    }
}
