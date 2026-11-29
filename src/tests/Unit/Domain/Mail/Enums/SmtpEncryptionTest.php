<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Mail\Enums;

use App\Domain\Mail\Enums\SmtpEncryption;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SmtpEncryptionTest extends TestCase
{
    public function test_stored_values_are_read_without_case_or_spaces(): void
    {
        $this->assertSame(SmtpEncryption::Ssl, SmtpEncryption::fromStored(' SSL '));
        $this->assertSame(SmtpEncryption::Tls, SmtpEncryption::fromStored('tls'));
        $this->assertSame(SmtpEncryption::None, SmtpEncryption::fromStored(''));
        $this->assertSame(SmtpEncryption::None, SmtpEncryption::fromStored('  '));
    }

    public function test_an_unknown_stored_value_requires_encryption(): void
    {
        $this->assertSame(SmtpEncryption::Tls, SmtpEncryption::fromStored('starttls'));
    }

    /**
     * @return array<string, array{SmtpEncryption, int, string, bool}>
     */
    public static function schemes(): array
    {
        return [
            'SSL on 587' => [SmtpEncryption::Ssl, 587, 'smtps', false],
            'SSL on 465' => [SmtpEncryption::Ssl, 465, 'smtps', false],
            'TLS on 587' => [SmtpEncryption::Tls, 587, 'smtp', true],
            'TLS on 465' => [SmtpEncryption::Tls, 465, 'smtps', false],
            'none on 587' => [SmtpEncryption::None, 587, 'smtp', false],
            'none on 465' => [SmtpEncryption::None, 465, 'smtps', false],
        ];
    }

    #[DataProvider('schemes')]
    public function test_the_choice_and_the_port_decide_the_scheme(
        SmtpEncryption $encryption,
        int $port,
        string $scheme,
        bool $requiresStartTls,
    ): void {
        $this->assertSame($scheme, $encryption->scheme($port));
        $this->assertSame($requiresStartTls, $encryption->requiresStartTls($port));
    }

    public function test_every_choice_has_a_translation_key(): void
    {
        $this->assertSame(
            ['tls', 'ssl', 'none'],
            array_map(fn (SmtpEncryption $case): string => $case->translationKey(), SmtpEncryption::cases()),
        );
    }
}
