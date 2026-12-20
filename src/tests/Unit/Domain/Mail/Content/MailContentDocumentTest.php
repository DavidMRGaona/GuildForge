<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Mail\Content;

use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MailContentDocumentTest extends TestCase
{
    public function test_document_round_trips(): void
    {
        $document = new MailContentDocument(
            subject: 'Renueva, {{name}}',
            body: '<p>Paga por transferencia</p>',
            signOff: 'Un saludo',
            mainButton: new MailButton('Pagar', 'https://pagos.example.test/cuota'),
            extraButtons: [new MailButton('Normas', '/normas'), new MailButton('Contacto', '{{contact_url}}')],
            fingerprint: 'abc',
        );

        $this->assertEquals($document, MailContentDocument::fromJson($document->toJson()));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unreadable(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'broken json' => ['{'],
            'another version' => ['{"version":2,"subject":"x"}'],
            'not a string' => [42],
            'a list' => ['[1,2]'],
            'no version' => ['{"subject":"x"}'],
        ];
    }

    #[DataProvider('unreadable')]
    public function test_unreadable_documents_are_null(mixed $stored): void
    {
        $this->assertNull(MailContentDocument::fromJson($stored));
    }

    public function test_null_and_empty_slots_differ(): void
    {
        $document = MailContentDocument::fromJson((new MailContentDocument(
            subject: null,
            body: '',
            signOff: null,
            mainButton: null,
            extraButtons: [],
            fingerprint: 'f',
        ))->toJson());

        $this->assertInstanceOf(MailContentDocument::class, $document);
        $this->assertNull($document->subject);
        $this->assertSame('', $document->body);
        $this->assertNull($document->signOff);
        $this->assertNull($document->mainButton);
    }

    public function test_slots_that_are_not_strings_are_original(): void
    {
        $document = MailContentDocument::fromJson('{"version":1,"subject":["x"],"body":5,"sign_off":true,"main_button":"x","extra_buttons":"x","fingerprint":7}');

        $this->assertInstanceOf(MailContentDocument::class, $document);
        $this->assertNull($document->subject);
        $this->assertNull($document->body);
        $this->assertNull($document->signOff);
        $this->assertNull($document->mainButton);
        $this->assertSame([], $document->extraButtons);
        $this->assertSame('', $document->fingerprint);
    }

    public function test_unreadable_buttons_are_dropped(): void
    {
        $document = MailContentDocument::fromJson('{"version":1,"extra_buttons":[{"label":"A","url":"/a"},{"label":5},"x",{"url":"/b"}],"fingerprint":"f"}');

        $this->assertEquals([new MailButton('A', '/a')], $document?->extraButtons);
    }

    public function test_extra_buttons_are_capped_at_two(): void
    {
        $document = new MailContentDocument(
            subject: null,
            body: null,
            signOff: null,
            mainButton: null,
            extraButtons: [new MailButton('A', '/a'), new MailButton('B', '/b'), new MailButton('C', '/c')],
            fingerprint: 'f',
        );

        $this->assertCount(MailContentDocument::MAX_EXTRA_BUTTONS, $document->extraButtons);
        $this->assertCount(2, MailContentDocument::fromJson('{"version":1,"extra_buttons":[{"label":"A","url":"/a"},{"label":"B","url":"/b"},{"label":"C","url":"/c"}],"fingerprint":"f"}')?->extraButtons ?? []);
    }

    public function test_placeholders_used_reads_text_and_merge_tags(): void
    {
        $document = new MailContentDocument(
            subject: '{{name}}, tu cuota',
            body: '<p>Hola <span data-type="mergeTag" data-id="site"></span> y {{amount}}</p><p><span data-id="date" data-type="mergeTag"></span></p>',
            signOff: 'Saludos de {{ site }}',
            mainButton: new MailButton('Pagar {{amount}}', '{{renew_url}}'),
            extraButtons: [new MailButton('Ver', '{{event_url}}')],
            fingerprint: 'f',
        );

        $this->assertSame(['amount', 'date', 'event_url', 'name', 'renew_url', 'site'], $document->placeholdersUsed());
    }

    public function test_json_keeps_slashes_and_accents_readable(): void
    {
        $json = (new MailContentDocument(
            subject: 'Cuota de socio',
            body: '<p>Información</p>',
            signOff: null,
            mainButton: new MailButton('Pagar', 'https://x.test/a/b'),
            extraButtons: [],
            fingerprint: 'f',
        ))->toJson();

        $this->assertStringContainsString('https://x.test/a/b', $json);
        $this->assertStringContainsString('Información', $json);
        $this->assertStringContainsString('"version":1', $json);
    }
}
