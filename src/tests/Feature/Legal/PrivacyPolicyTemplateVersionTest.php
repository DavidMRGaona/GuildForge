<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Infrastructure\Legal\PrivacyPolicyTemplate;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What a site that follows the template publishes is the template's HTML plus the clauses of
 * `lang/es/legal.php` (`retention`) that fill its labels. Changing either changes that text without
 * anybody saving anything, so both are tied to PrivacyPolicyTemplate::VERSION: a change here makes
 * this test fail until the version is raised (sites are then offered the new text) and the new
 * fingerprint is added under it.
 */
final class PrivacyPolicyTemplateVersionTest extends TestCase
{
    /**
     * The fingerprint of each version, never edited once released: a new version gets a new line.
     *
     * @var array<int, string>
     */
    private const array FINGERPRINTS = [
        1 => 'c2e3b91eb6e84e29defacb3e9cf88c985f66fedd48be234d708d18f26549fff1',
        2 => '908e5f10d6e70e31d021b4a08cb4c58e2887caf0f8f85ed079440e2422df8255',
        3 => '35a56e8d7c4fb89d28d20c4a20f98ea29373658b0e982ed76ae13870c2057b97',
        4 => 'd966df0ed557ee743d7955a2844cf48c09bc96ddc671d717bc2ae4355546ea66',
        5 => 'c03370aff484d1a84a2c95c30d761b5bf96acbee2f91eb19647c26c63cd9a49b',
        6 => '6c64613807f4f32f8e0c43780a244cdddab70d4fd2c0b537e270bedd55977563',
    ];

    #[Test]
    public function the_template_and_its_clauses_match_the_fingerprint_of_the_current_version(): void
    {
        $this->assertSame(
            self::FINGERPRINTS[PrivacyPolicyTemplate::VERSION],
            $this->fingerprint(),
            'The privacy policy template or its retention clauses changed. Raise PrivacyPolicyTemplate::VERSION and add the new fingerprint ('.$this->fingerprint().') under it.',
        );
    }

    private function fingerprint(): string
    {
        $clauses = require lang_path('es/legal.php');

        return hash('sha256', PrivacyPolicyTemplate::content()."\n".json_encode($clauses['retention'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
