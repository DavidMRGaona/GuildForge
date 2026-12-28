<?php

declare(strict_types=1);

namespace App\Application\Registration\Services;

use App\Application\Registration\DTOs\RegistrationPrivacyNoticeDTO;
use App\Application\Registration\DTOs\TermsAcceptanceDTO;

/**
 * The legal side of creating an account (core#1308): the terms, which are accepted, and the privacy policy, which only
 * informs. The form and the server ask the same, so nothing is asked for that is not checked afterwards. Nothing here
 * throws: a failure never closes the registration of a site.
 */
interface RegistrationLegalInterface
{
    /**
     * Whether the terms have to be accepted: their page is published and says something. Not while that cannot be read.
     */
    public function termsAsked(): bool;

    /**
     * What is kept of somebody who ticked the box: when, and the version in force now. Null when the terms are not
     * asked for, so an acceptance nobody asked for is never kept.
     */
    public function acceptTerms(): ?TermsAcceptanceDTO;

    /**
     * Who keeps the data, where to write and whether the policy can be linked.
     */
    public function privacyNotice(): RegistrationPrivacyNoticeDTO;
}
