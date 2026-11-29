<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Media\Sources;

use App\Application\Bots\Services\BotRegistryInterface;
use App\Application\Bots\Services\BotsInterface;
use App\Application\Media\Contracts\ShowsMediaPreviews;
use App\Application\Media\Services\MediaSourceRegistryInterface;
use App\Domain\Media\ValueObjects\MediaFileId;
use App\Filament\Media\Sources\BotAvatarMediaSource;
use App\Filament\Pages\BotsPage;
use App\Infrastructure\Bots\BotRegistry;
use App\Infrastructure\Media\Sources\AvatarMediaSource;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Bots\FakeBot;
use Tests\TestCase;

/**
 * The avatars of bots (core#875), stored by the «Bots» page under `bots/`: public images of authors, so the
 * library shows them and links to the page.
 */
final class BotAvatarMediaSourceTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $registry = new BotRegistry($this->app);
        $registry->register(FakeBot::class, 'forum');
        $this->app->instance(BotRegistryInterface::class, $registry);
    }

    public function test_it_claims_the_bots_folder_shows_previews_and_is_registered(): void
    {
        $source = $this->source();

        $this->assertSame('core.bot-avatar', $source->type());
        $this->assertSame(['bots/'], $source->folders());
        $this->assertSame([], $source->excludedSubfolders());
        $this->assertFalse($source->hidden());
        $this->assertSame(__('filament.media_library.sources.bot_avatars'), $source->label());
        $this->assertContains(ShowsMediaPreviews::class, class_implements($source));
        $this->assertContains('core.bot-avatar', array_map(
            static fn ($registered): string => $registered->type(),
            app(MediaSourceRegistryInterface::class)->sources(),
        ));
    }

    public function test_each_bot_with_an_avatar_uses_it_under_its_label_and_people_never_do(): void
    {
        $bot = $this->bot();
        $bot->forceFill(['avatar_public_id' => 'bots/2026/11/a.png'])->save();
        UserModel::factory()->create(['avatar_public_id' => 'avatars/2026/11/person.png']);

        $usages = iterator_to_array($this->source()->usages(), false);

        $this->assertCount(1, $usages);
        $this->assertSame($bot->id, $usages[0]->recordId);
        $this->assertSame('Publicador del foro', $usages[0]->title);
        $this->assertSame(__('filament.media_library.roles.avatar'), $usages[0]->role);
        $this->assertFalse($usages[0]->hidden);
        $this->assertTrue($this->source()->usesFile(new MediaFileId('bots/2026/11/a')));
        $this->assertFalse($this->source()->usesFile(new MediaFileId('avatars/2026/11/person')));
        $this->assertCount(1, $this->source()->usagesFor($bot->id));
        $this->assertSame([], $this->source()->usagesFor('not-a-uuid'));
    }

    public function test_the_avatars_source_leaves_bots_to_it_but_still_counts_their_files(): void
    {
        $bot = $this->bot();
        $bot->forceFill(['avatar_public_id' => 'avatars/2026/10/old.png'])->save();
        $avatars = app(AvatarMediaSource::class);

        $this->assertSame([], iterator_to_array($avatars->usages(), false));
        $this->assertSame([], $avatars->usagesFor($bot->id));
        $this->assertTrue($avatars->usesFile(new MediaFileId('avatars/2026/10/old')));
        // The bots source names it instead, wherever it is stored
        $this->assertCount(1, iterator_to_array($this->source()->usages(), false));
    }

    public function test_it_links_to_the_bots_page_only_for_whoever_may_open_it(): void
    {
        $bot = $this->bot();
        $bot->forceFill(['avatar_public_id' => 'bots/2026/11/a.png'])->save();

        $this->assertSame(BotsPage::getUrl(), $this->source()->editUrl($bot->id, $this->editorWithPermissions(['bots.manage'])));
        $this->assertNull($this->source()->editUrl($bot->id, $this->editorWithPermissions(['media.view_any'])));
    }

    private function source(): BotAvatarMediaSource
    {
        return app(BotAvatarMediaSource::class);
    }

    private function bot(): UserModel
    {
        return UserModel::query()->withBots()->findOrFail(app(BotsInterface::class)->id('forum.publisher'));
    }
}
