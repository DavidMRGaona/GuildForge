<?php

declare(strict_types=1);

namespace Tests\Feature\Mail\Content;

use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SettingsMailContentStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_save_find_and_reset_round_trip(): void
    {
        $store = $this->app->make(MailContentStoreInterface::class);
        $document = $this->document();

        $store->save('core.welcome', $document);

        $this->assertEquals($document, $store->find('core.welcome'));
        $this->assertSame($document->toJson(), DB::table('settings')->where('key', 'mail_content:core.welcome')->value('value'));
    }

    public function test_reset_leaves_no_document(): void
    {
        $store = $this->app->make(MailContentStoreInterface::class);
        $store->save('core.welcome', $this->document());

        $store->reset('core.welcome');

        $this->assertNull($store->find('core.welcome'));
        $this->assertSame('', DB::table('settings')->where('key', 'mail_content:core.welcome')->value('value'));
    }

    public function test_a_mail_never_saved_has_no_document(): void
    {
        $this->assertNull($this->app->make(MailContentStoreInterface::class)->find('core.welcome'));
    }

    public function test_an_unreadable_row_is_no_document(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('mail_content:core.welcome', '{"version":');

        $this->assertNull($this->app->make(MailContentStoreInterface::class)->find('core.welcome'));
    }

    public function test_customized_keys_reads_the_table(): void
    {
        $store = $this->app->make(MailContentStoreInterface::class);
        $store->save('core.welcome', $this->document());
        $store->save('memberships.expiring', $this->document());
        $store->save('memberships.expired', $this->document());
        $store->reset('memberships.expired');
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('mail_content_other', 'x');
        $settings->set('mailXcontent:core.other', 'x');

        $this->assertSame(['core.welcome', 'memberships.expiring'], $store->customizedKeys());
    }

    private function document(): MailContentDocument
    {
        return new MailContentDocument(
            subject: 'Bienvenida a {{site}}',
            body: '<p>Hola</p>',
            signOff: null,
            mainButton: new MailButton('Entrar', '{{login_url}}'),
            extraButtons: [],
            fingerprint: 'f',
        );
    }
}
