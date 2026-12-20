<?php

declare(strict_types=1);

namespace Tests\Feature\Mail\Content;

use App\Application\Content\DTOs\EditorTextDTO;
use App\Application\Content\Services\EditorTextSourceRegistryInterface;
use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use App\Infrastructure\Content\Sources\MailContentTextSource;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class MailContentTextSourceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_registered_with_mail_folder(): void
    {
        $source = app(EditorTextSourceRegistryInterface::class)->source('mail');

        $this->assertInstanceOf(MailContentTextSource::class, $source);
        $this->assertSame('mail/content/', $source->folder()->claim());
    }

    public function test_reads_only_body_from_the_table(): void
    {
        $this->store('core.welcome', '<p>Hola <img src="/storage/a.png"></p>');
        $this->store('memberships.expiring', null);
        $this->store('memberships.expired', '');

        $texts = iterator_to_array(app(MailContentTextSource::class)->texts(), false);

        $this->assertEquals([new EditorTextDTO('core.welcome', '<p>Hola <img src="/storage/a.png"></p>', 'mail#core.welcome')], $texts);
    }

    public function test_reads_the_table_not_the_cache(): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->get('anything');
        $this->store('core.welcome', '<p>Antes</p>');
        $settings->get('anything');
        DB::table('settings')->where('key', 'mail_content:core.welcome')->update(['value' => $this->document('<p>Después</p>')->toJson()]);

        $texts = iterator_to_array(app(MailContentTextSource::class)->texts(), false);

        $this->assertSame('<p>Después</p>', $texts[0]->html);
    }

    public function test_an_unreadable_row_throws(): void
    {
        DB::table('settings')->where('key', 'mail_content:core.welcome')->delete();
        app(SettingsServiceInterface::class)->set('mail_content:core.welcome', '{"version":1,');

        $this->expectException(RuntimeException::class);

        iterator_to_array(app(MailContentTextSource::class)->texts(), false);
    }

    public function test_replace_rewrites_only_that_body(): void
    {
        $this->store('core.welcome', '<p>Hola <img src="/storage/a.png"></p>');
        $source = app(MailContentTextSource::class);
        [$text] = iterator_to_array($source->texts(), false);

        $this->assertTrue($source->replace($text, '<p>Hola <img src="https://res.example.com/mail/content/a.png"></p>'));

        $stored = app(MailContentStoreInterface::class)->find('core.welcome');
        $this->assertSame('<p>Hola <img src="https://res.example.com/mail/content/a.png"></p>', $stored?->body);
        $this->assertSame('Asunto', $stored->subject);
        $this->assertEquals(new MailButton('Entrar', '/entrar'), $stored->mainButton);
        $this->assertSame('f', $stored->fingerprint);
    }

    public function test_changed_meanwhile_is_not_written(): void
    {
        $this->store('core.welcome', '<p>Uno</p>');
        $source = app(MailContentTextSource::class);
        [$text] = iterator_to_array($source->texts(), false);
        $this->store('core.welcome', '<p>Otro</p>');

        $this->assertFalse($source->replace($text, '<p>Movido</p>'));
        $this->assertSame('<p>Otro</p>', app(MailContentStoreInterface::class)->find('core.welcome')?->body);
    }

    public function test_an_unknown_id_is_not_written(): void
    {
        $this->assertFalse(app(MailContentTextSource::class)->replace(new EditorTextDTO('core.nothing', '<p>x</p>', 'mail#core.nothing'), '<p>y</p>'));
    }

    private function store(string $key, ?string $body): void
    {
        app(MailContentStoreInterface::class)->save($key, $this->document($body));
    }

    private function document(?string $body): MailContentDocument
    {
        return new MailContentDocument('Asunto', $body, null, new MailButton('Entrar', '/entrar'), [], 'f');
    }
}
