<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Mail\Content;

use App\Application\Mail\Content\DTOs\EditableMailSlotsDTO;
use App\Application\Mail\Content\MailContentRules;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Mail\Content\FakeEditableMail;
use Tests\TestCase;

final class MailContentRulesTest extends TestCase
{
    public function test_a_valid_document_has_no_errors(): void
    {
        $this->assertSame([], $this->errors($this->document(
            subject: 'Hola {{ name }}',
            body: '<p>Ven <span data-type="mergeTag" data-id="name"></span></p>',
            signOff: 'Saludos',
            mainButton: new MailButton('Ver', '{{event_url}}'),
            extraButtons: [new MailButton('Normas', '/normas'), new MailButton('Pagar', 'https://pagos.example.test')],
        )));
    }

    public function test_unknown_placeholder_is_an_error_on_its_field(): void
    {
        $errors = $this->errors($this->document(
            subject: 'Hola {{nombre}}',
            body: '<p><span data-type="mergeTag" data-id="amount"></span></p>',
            signOff: 'Adiós {{site}}',
        ));

        $this->assertSame(['subject', 'body', 'sign_off'], array_keys($errors));
        $this->assertStringContainsString('nombre', $errors['subject']);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function targets(): array
    {
        return [
            'javascript' => ['javascript:alert(1)', false],
            'plain http' => ['http://example.test', false],
            'protocol relative' => ['//example.test', false],
            'empty' => ['', false],
            'path' => ['/socios', true],
            'https' => ['https://example.test/pagar', true],
            'link placeholder' => ['{{event_url}}', true],
            'link placeholder with spaces' => ['{{ event_url }}', true],
            'non-link placeholder' => ['{{name}}', false],
            'unknown placeholder' => ['{{other_url}}', false],
            'placeholder inside a url' => ['https://example.test/{{name}}', false],
        ];
    }

    #[DataProvider('targets')]
    public function test_button_target_must_be_https_path_or_link_placeholder(string $url, bool $valid): void
    {
        $errors = $this->errors($this->document(mainButton: new MailButton('Ver', $url)));

        $this->assertSame($valid, ! array_key_exists('main_button.url', $errors));
    }

    public function test_button_labels_take_no_placeholders(): void
    {
        $errors = $this->errors($this->document(
            mainButton: new MailButton('Hola {{name}}', '/a'),
            extraButtons: [new MailButton('Ver {{ name }}', '/b')],
        ));

        $this->assertArrayHasKey('main_button.label', $errors);
        $this->assertArrayHasKey('extra_buttons.0.label', $errors);
    }

    public function test_a_subject_cannot_be_blank(): void
    {
        $this->assertArrayHasKey('subject', $this->errors($this->document(subject: '   ')));
    }

    public function test_a_button_needs_a_label(): void
    {
        $errors = $this->errors($this->document(mainButton: new MailButton('  ', '/a')));

        $this->assertArrayHasKey('main_button.label', $errors);
    }

    public function test_lengths_are_bounded(): void
    {
        $errors = $this->errors($this->document(
            subject: str_repeat('a', MailContentRules::MAX_SUBJECT + 1),
            body: '<p>'.str_repeat('a', MailContentRules::MAX_BODY).'</p>',
            signOff: str_repeat('a', MailContentRules::MAX_SIGN_OFF + 1),
            mainButton: new MailButton(str_repeat('a', MailContentRules::MAX_BUTTON_LABEL + 1), '/a'),
        ));

        $this->assertSame(['subject', 'body', 'sign_off', 'main_button.label'], array_keys($errors));
    }

    public function test_slots_not_offered_are_errors(): void
    {
        $mail = new class extends FakeEditableMail
        {
            public function slots(): EditableMailSlotsDTO
            {
                return new EditableMailSlotsDTO(subject: false, body: true, signOff: false, mainButton: false, extraButtons: false);
            }
        };

        $errors = (new MailContentRules)->errors($mail, $this->document(
            subject: 'x',
            signOff: 'y',
            mainButton: new MailButton('Ver', '/a'),
            extraButtons: [new MailButton('Más', '/b')],
        ));

        $this->assertSame(['subject', 'sign_off', 'main_button', 'extra_buttons'], array_keys($errors));
    }

    /**
     * @return array<string, string>
     */
    private function errors(MailContentDocument $document): array
    {
        return (new MailContentRules)->errors(new class extends FakeEditableMail {}, $document);
    }

    /**
     * @param  list<MailButton>  $extraButtons
     */
    private function document(
        ?string $subject = null,
        ?string $body = null,
        ?string $signOff = null,
        ?MailButton $mainButton = null,
        array $extraButtons = [],
    ): MailContentDocument {
        return new MailContentDocument($subject, $body, $signOff, $mainButton, $extraButtons, 'f');
    }
}
