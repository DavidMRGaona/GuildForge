<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

/**
 * Everywhere the versions of the legal pages say a datum (core#1286). It is for the screen: never stored nor logged.
 */
final readonly class LegalDatumSearchDTO
{
    public function __construct(
        /** @var list<LegalDatumGroupDTO> in the order of the pages, the newest versions first */
        public array $groups,
        /** @var list<string> pages (slugs) whose text in the editor says it although their latest version does not */
        public array $inEditor = [],
        /** @var array<string, bool> the other texts kept of the privacy policy that say it (PrivacyPolicyText), and whether the page uses them now */
        public array $policyTexts = [],
        /** Whether the page of the policy shows the assembled one, which nobody edits */
        public bool $policyIsAssembled = false,
    ) {}
}
