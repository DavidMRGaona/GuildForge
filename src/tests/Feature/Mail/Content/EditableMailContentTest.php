<?php

declare(strict_types=1);

namespace Tests\Feature\Mail\Content;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\EditableMailSlotsDTO;
use App\Application\Mail\Content\DTOs\MailContentBlock;
use App\Application\Mail\Content\DTOs\ResolvedMailContentDTO;
use App\Application\Mail\Content\Services\EditableMailContentInterface;
use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\Support\Mail\Content\FakeEditableMail;
use Tests\TestCase;

final class EditableMailContentTest extends TestCase
{
    use RefreshDatabase;

    private const string KEY = 'example-module.reminder';

    private const string IMAGE = 'mail/content/2026/12/3f2b8c1e-0d4a-4f6e-9a7b-1c2d3e4f5a6b.jpg';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('images');
        $this->registerMail(new class extends FakeEditableMail {});
    }

    public function test_not_customized_returns_original(): void
    {
        $content = $this->content();

        $this->assertFalse($content->customized);
        $this->assertNull($content->subject);
        $this->assertNull($content->body);
        $this->assertNull($content->signOff);
        $this->assertNull($content->mainButton);
        $this->assertSame([], $content->extraButtons);
    }

    public function test_an_unknown_mail_returns_original(): void
    {
        $this->assertFalse($this->app->make(EditableMailContentInterface::class)->for('example-module.unknown', [])->customized);
    }

    public function test_customized_slots_replace_and_others_stay_null(): void
    {
        $this->save(subject: 'Te esperamos, {{name}}', body: '<p>Trae tu lista, <span data-type="mergeTag" data-id="name"></span>.</p>');

        $content = $this->content();

        $this->assertTrue($content->customized);
        $this->assertSame('Te esperamos, Ana', $content->subject);
        $this->assertInstanceOf(MailContentBlock::class, $content->body);
        $this->assertStringContainsString('Trae tu lista, Ana.', $content->body->html);
        $this->assertSame('Trae tu lista, Ana.', $content->body->text);
        $this->assertNull($content->signOff);
        $this->assertNull($content->mainButton);
    }

    public function test_values_are_literal_text(): void
    {
        $this->save(
            subject: '{{name}}',
            body: '<p><span data-type="mergeTag" data-id="name"></span> y {{name}}</p>',
            signOff: 'Firmado: {{name}}',
        );

        $content = $this->content(name: '<b>Ana</b> [x](y) *z*');

        $this->assertSame('<b>Ana</b> [x](y) *z*', $content->subject);
        $this->assertStringContainsString('&lt;b&gt;Ana&lt;/b&gt; [x](y) *z* y &lt;b&gt;Ana&lt;/b&gt;', $content->body->html ?? '');
        $this->assertStringNotContainsString('<b>', $content->body->html ?? '');
        $this->assertSame('<b>Ana</b> [x](y) *z* y <b>Ana</b> [x](y) *z*', $content->body?->text);
        $this->assertStringContainsString('&lt;b&gt;Ana&lt;/b&gt;', $content->signOff->html ?? '');
        $this->assertSame('Firmado: <b>Ana</b> [x](y) *z*', $content->signOff?->text);
    }

    public function test_empty_body_on_purpose_removes_original_lines(): void
    {
        $this->save(body: '');

        $content = $this->content();

        $this->assertInstanceOf(MailContentBlock::class, $content->body);
        $this->assertTrue($content->body->isEmpty());
    }

    public function test_multi_paragraph_body_stays_on_one_line(): void
    {
        $this->save(body: "<p>Uno</p>\n\n<ul>\n<li><p>Dos</p></li>\n</ul>\n<p><a href=\"https://pagos.example.test/cuota\">Paga aquí</a></p>");

        $body = $this->content()->body;

        $this->assertStringNotContainsString("\n", $body->html ?? "\n");
        $this->assertStringContainsString('<li>', $body->html ?? '');
        $this->assertSame("Uno\n- Dos\nPaga aquí (https://pagos.example.test/cuota)", $body?->text);
    }

    public function test_unreadable_document_sends_original(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set(MailContentStoreInterface::PREFIX.self::KEY, '{"version":1,');

        $this->assertFalse($this->content()->customized);
    }

    public function test_failing_store_sends_original_and_warns(): void
    {
        $log = Log::spy();
        $store = Mockery::mock(MailContentStoreInterface::class);
        $store->shouldReceive('find')->andThrow(new RuntimeException('database down: secret'));
        $this->app->instance(MailContentStoreInterface::class, $store);

        $this->assertFalse($this->content()->customized);
        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => $context['mail_key'] === self::KEY
            && $context['exception'] === RuntimeException::class
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret'))->once();
    }

    public function test_foreign_images_are_dropped(): void
    {
        $own = Storage::disk('images')->url(self::IMAGE);
        $other = 'articles/content/2026/12/0b7e7c1e-6a0f-4c56-9d0e-1b2f3a4c5d6e.jpg';
        $this->save(body: '<p>Mira</p>'
            .'<img src="'.$own.'" data-id="'.self::IMAGE.'" alt="Local">'
            .'<img src="'.Storage::disk('images')->url($other).'" data-id="'.$other.'" alt="Otro">'
            .'<img src="https://tracker.example/p.gif" alt="Rastreo">');

        $html = $this->content()->body->html ?? '';

        $this->assertStringContainsString('alt="Local"', $html);
        $this->assertStringNotContainsString('alt="Otro"', $html);
        $this->assertStringNotContainsString('tracker.example', $html);
    }

    public function test_removed_placeholder_restores_that_slot_only(): void
    {
        $this->save(subject: 'Hola {{name}}', signOff: 'Pago: {{amount}}');

        $content = $this->content();

        $this->assertSame('Hola Ana', $content->subject);
        $this->assertNull($content->signOff);
    }

    public function test_slots_the_mail_no_longer_offers_stay_original(): void
    {
        $this->save(subject: 'Hola');
        $this->registerMail(new class extends FakeEditableMail
        {
            public function slots(): EditableMailSlotsDTO
            {
                return new EditableMailSlotsDTO(subject: false, body: true, signOff: true, mainButton: true, extraButtons: true);
            }
        });

        $this->assertNull($this->content()->subject);
    }

    public function test_link_placeholder_button_and_path_button_become_absolute(): void
    {
        $this->save(
            mainButton: new MailButton('Ver', '{{event_url}}'),
            extraButtons: [new MailButton('Normas', '/normas'), new MailButton('Pagar', 'https://pagos.example.test/cuota')],
        );

        $content = $this->content();

        $this->assertSame('https://example.test/eventos/partida', $content->mainButton?->url);
        $this->assertSame([url('/normas'), 'https://pagos.example.test/cuota'], array_map(static fn (MailButton $button): string => $button->url, $content->extraButtons));
    }

    public function test_a_button_whose_target_does_not_resolve_is_dropped(): void
    {
        $this->save(
            mainButton: new MailButton('Ver', '{{event_url}}'),
            extraButtons: [new MailButton('Mal', 'javascript:alert(1)'), new MailButton('Bien', '/a')],
        );

        $content = $this->app->make(EditableMailContentInterface::class)->for(self::KEY, ['name' => 'Ana', 'event_url' => 'javascript:alert(1)']);

        $this->assertNull($content->mainButton);
        $this->assertCount(1, $content->extraButtons);
    }

    public function test_resolve_uses_the_given_document_not_the_store(): void
    {
        $this->save(subject: 'Guardado');

        $content = $this->app->make(EditableMailContentInterface::class)->resolve(
            self::KEY,
            new MailContentDocument('Sin guardar, {{name}}', null, null, null, [], ''),
            ['name' => 'Ana'],
        );

        $this->assertSame('Sin guardar, Ana', $content->subject);
        $this->assertTrue($content->customized);
    }

    public function test_a_label_with_a_placeholder_drops_the_button(): void
    {
        $this->save(mainButton: new MailButton('Hola {{name}}', '{{event_url}}'), extraButtons: [new MailButton('Ver {{name}}', '/a')]);

        $content = $this->content();

        $this->assertNull($content->mainButton);
        $this->assertSame([], $content->extraButtons);
    }

    public function test_a_subject_that_resolves_blank_is_original(): void
    {
        $this->save(subject: '{{name}}');

        $this->assertNull($this->app->make(EditableMailContentInterface::class)->for(self::KEY, ['event_url' => 'https://example.test'])->subject);
    }

    public function test_a_missing_value_is_empty(): void
    {
        $this->save(subject: 'Hola {{name}}');

        $content = $this->app->make(EditableMailContentInterface::class)->for(self::KEY, ['event_url' => 'https://example.test']);

        $this->assertSame('Hola', $content->subject);
    }

    private function content(string $name = 'Ana'): ResolvedMailContentDTO
    {
        return $this->app->make(EditableMailContentInterface::class)->for(self::KEY, [
            'name' => $name,
            'event_url' => 'https://example.test/eventos/partida',
        ]);
    }

    /**
     * @param  list<MailButton>  $extraButtons
     */
    private function save(
        ?string $subject = null,
        ?string $body = null,
        ?string $signOff = null,
        ?MailButton $mainButton = null,
        array $extraButtons = [],
    ): void {
        $this->app->make(MailContentStoreInterface::class)->save(self::KEY, new MailContentDocument($subject, $body, $signOff, $mainButton, $extraButtons, 'f'));
    }

    private function registerMail(EditableMailInterface $mail): void
    {
        static $bindings = 0;
        $id = 'editable-mail-'.(++$bindings);
        $this->app->bind($id, static fn (): EditableMailInterface => $mail);
        $registry = $this->app->make(EditableMailRegistryInterface::class);
        $registry->unregisterModule('example-module');
        $registry->register($id, 'example-module');
    }
}
