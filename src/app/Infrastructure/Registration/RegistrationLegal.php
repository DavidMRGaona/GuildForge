<?php

declare(strict_types=1);

namespace App\Infrastructure\Registration;

use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\LegalPageVersionDTO;
use App\Application\Legal\Services\LegalMailNoticeServiceInterface;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Registration\DTOs\RegistrationPrivacyNoticeDTO;
use App\Application\Registration\DTOs\TermsAcceptanceDTO;
use App\Application\Registration\Services\RegistrationLegalInterface;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Text\LegalTextFingerprint;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class RegistrationLegal implements RegistrationLegalInterface
{
    private const string TERMS = 'terminos-y-condiciones';

    private const string PRIVACY = 'politica-de-privacidad';

    public function __construct(
        private LegalTextStoreInterface $texts,
        private LegalPageVersionsInterface $versions,
        private LegalMailNoticeServiceInterface $legal,
    ) {}

    public function termsAsked(): bool
    {
        return $this->asked() === true;
    }

    public function acceptTerms(): ?TermsAcceptanceDTO
    {
        // Unknown is not «no»: whoever ticked the box saw it, so the day is kept
        if ($this->asked() === false) {
            return null;
        }

        try {
            $version = $this->versions->versionInForce(self::TERMS);
        } catch (LegalHistoryNotWritableException $exception) {
            // Whoever creates the account logs it, with its id
            return new TermsAcceptanceDTO(now()->toDateTimeImmutable(), null, $exception->reason);
        }

        // Unpublished or emptied at that very moment
        if (! $version instanceof LegalPageVersionDTO || ! $version->published) {
            return null;
        }

        return new TermsAcceptanceDTO(now()->toDateTimeImmutable(), $version->id);
    }

    public function privacyNotice(): RegistrationPrivacyNoticeDTO
    {
        $entity = $this->legal->entity();

        return new RegistrationPrivacyNoticeDTO(
            controller: $entity->name,
            email: $entity->dpoEmail ?? $entity->email,
            policyPublished: $this->shown(self::PRIVACY)?->published === true,
        );
    }

    /** Null when it cannot be known */
    private function asked(): ?bool
    {
        $terms = $this->shown(self::TERMS);

        return $terms instanceof LegalPageSnapshotDTO ? $terms->published && ! LegalTextFingerprint::blank($terms->content) : null;
    }

    private function shown(string $page): ?LegalPageSnapshotDTO
    {
        try {
            return $this->texts->read()[$page] ?? null;
        } catch (Throwable $exception) {
            Log::warning('A legal page could not be read for the registration', ['page' => $page, 'exception' => $exception::class]);

            return null;
        }
    }
}
