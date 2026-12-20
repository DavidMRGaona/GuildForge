<?php

declare(strict_types=1);

namespace Tests\Integration\Filament\Media\Sources;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Application\Media\Services\MediaFileIdResolverInterface;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Mail\Content\MailContentDocument;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Filament\Media\Sources\MailContentMediaSource;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use RuntimeException;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Mail\Content\FakeEditableMail;
use Tests\TestCase;

final class MailContentMediaSourceTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    private const string BASE = 'https://res.cloudinary.com/demo/image/upload/';

    public function test_claims_the_mail_folder(): void
    {
        $source = app(MailContentMediaSource::class);

        $this->assertSame('mail', $source->type());
        $this->assertSame('Contenido de los correos', $source->label());
        $this->assertSame(['mail/'], $source->folders());
        $this->assertFalse($source->hidden());
        $this->assertSame('mail', app(MediaSourceRegistryInterface::class)->claimingSource(new MediaFileId('mail/content/2026/12/a'))?->type());
        $this->assertNull(app(MediaSourceRegistryInterface::class)->claimingSource(new MediaFileId('mails/x')));
    }

    public function test_media_source_counts_images_in_bodies(): void
    {
        $mail = new class extends FakeEditableMail {};
        $this->app->bind('media-test-mail', static fn (): EditableMailInterface => $mail);
        app(EditableMailRegistryInterface::class)->register('media-test-mail', 'example-module');
        $this->store('example-module.reminder', '<p><img src="'.self::BASE.'v1/guildforge/mail/content/2026/12/a.png"></p>');
        $this->store('memberships.gone', '<p><img src="'.self::BASE.'v1/guildforge/events/2026/12/b.png"></p>');
        $this->store('core.plain', '<p>Sin imágenes</p>');

        $rows = [];
        foreach (app(MailContentMediaSource::class)->usages() as $usage) {
            $rows[] = [app(MediaFileIdResolverInterface::class)->fromStoredPath($usage->storedPath)?->value, $usage->recordId, $usage->title];
        }
        sort($rows);

        $this->assertSame([
            ['events/2026/12/b', 'memberships.gone', 'memberships.gone'],
            ['mail/content/2026/12/a', 'example-module.reminder', 'Recordatorio de ejemplo'],
        ], $rows);
        $this->assertTrue(app(MailContentMediaSource::class)->usesFile(new MediaFileId('mail/content/2026/12/a')));
        $this->assertFalse(app(MailContentMediaSource::class)->usesFile(new MediaFileId('mail/content/2026/12/z')));
        $this->assertCount(1, app(MailContentMediaSource::class)->usagesFor('memberships.gone'));
    }

    public function test_an_unreadable_row_throws(): void
    {
        app(SettingsServiceInterface::class)->set('mail_content:core.welcome', '{"version":1,');

        $this->expectException(RuntimeException::class);

        iterator_to_array(app(MailContentMediaSource::class)->usages(), false);
    }

    public function test_edit_link_only_for_managers(): void
    {
        $source = app(MailContentMediaSource::class);

        $this->assertStringEndsWith('/admin/configuracion/contenido-de-los-correos?correo=core.welcome', (string) $source->editUrl('core.welcome', $this->editorWithPermissions(['mail.manage_content'])));
        $this->assertNull($source->editUrl('core.welcome', $this->editorWithPermissions(['mail.configure'])));
    }

    private function store(string $key, string $body): void
    {
        app(MailContentStoreInterface::class)->save($key, new MailContentDocument(null, $body, null, null, [], 'f'));
    }
}
