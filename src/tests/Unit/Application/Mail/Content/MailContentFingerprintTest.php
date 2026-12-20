<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Mail\Content;

use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Application\Mail\Content\MailContentFingerprint;
use PHPUnit\Framework\TestCase;
use Tests\Support\Mail\Content\FakeEditableMail;

final class MailContentFingerprintTest extends TestCase
{
    public function test_the_same_mail_has_the_same_fingerprint(): void
    {
        $this->assertSame(
            MailContentFingerprint::of(new class extends FakeEditableMail {}),
            MailContentFingerprint::of(new class extends FakeEditableMail {}),
        );
    }

    public function test_fingerprint_changes_with_default_text(): void
    {
        $changed = new class extends FakeEditableMail
        {
            public function defaultBody(): string
            {
                return '<p>Otra línea genérica.</p>';
            }
        };

        $this->assertNotSame(MailContentFingerprint::of(new class extends FakeEditableMail {}), MailContentFingerprint::of($changed));
    }

    public function test_fingerprint_changes_with_placeholders(): void
    {
        $changed = new class extends FakeEditableMail
        {
            public function placeholders(): array
            {
                return [new MailPlaceholderDTO('name', 'Nombre de la persona')];
            }
        };

        $this->assertNotSame(MailContentFingerprint::of(new class extends FakeEditableMail {}), MailContentFingerprint::of($changed));
    }

    public function test_placeholder_labels_and_order_do_not_count(): void
    {
        $relabelled = new class extends FakeEditableMail
        {
            public function placeholders(): array
            {
                return [
                    new MailPlaceholderDTO('event_url', 'Dirección del evento', isLink: true),
                    new MailPlaceholderDTO('name', 'Nombre'),
                ];
            }
        };

        $this->assertSame(MailContentFingerprint::of(new class extends FakeEditableMail {}), MailContentFingerprint::of($relabelled));
    }
}
