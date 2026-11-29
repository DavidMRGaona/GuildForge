<?php

declare(strict_types=1);

namespace Tests\Feature\Bots;

use App\Application\Bots\Services\BotEditorInterface;
use App\Application\Bots\Services\BotRegistryInterface;
use App\Application\Bots\Services\BotsInterface;
use App\Application\Media\Services\MediaFileReleaserInterface;
use App\Infrastructure\Bots\BotRegistry;
use App\Infrastructure\Bots\EloquentBotEditor;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Bots\FakeBot;
use Tests\TestCase;

/**
 * Changing a bot's name and avatar from the panel (core#875), never anybody else's.
 */
final class BotEditorTest extends TestCase
{
    use RefreshDatabase;

    private MediaFileReleaserInterface&MockInterface $releaser;

    protected function setUp(): void
    {
        parent::setUp();

        $registry = new BotRegistry($this->app);
        $registry->register(FakeBot::class, 'forum');
        $this->app->instance(BotRegistryInterface::class, $registry);

        $this->releaser = Mockery::mock(MediaFileReleaserInterface::class);
        $this->releaser->shouldIgnoreMissing();
        $this->app->instance(MediaFileReleaserInterface::class, $this->releaser);
    }

    public function test_it_is_bound(): void
    {
        $this->assertInstanceOf(EloquentBotEditor::class, $this->editor());
    }

    public function test_it_sets_the_name_trimmed_and_a_blank_one_means_the_site_name(): void
    {
        $bot = $this->bot();

        $this->assertTrue($this->editor()->update($bot->id, '  Heraldo  ', null));
        $this->assertSame('Heraldo', $bot->refresh()->display_name);

        $this->assertTrue($this->editor()->update($bot->id, " \u{00A0} ", null));
        $this->assertNull($bot->refresh()->display_name);

        $this->assertTrue($this->editor()->update($bot->id, null, null));
        $this->assertNull($bot->refresh()->display_name);
    }

    public function test_the_label_and_key_never_change(): void
    {
        $bot = $this->bot();

        $this->editor()->update($bot->id, 'Heraldo', null);

        $bot->refresh();
        $this->assertSame('Publicador del foro', $bot->name);
        $this->assertSame('forum.publisher', $bot->bot_key);
    }

    public function test_it_sets_an_avatar_in_the_bots_folder_and_releases_the_one_it_replaces(): void
    {
        $bot = $this->bot();

        $this->assertTrue($this->editor()->update($bot->id, null, 'bots/2026/11/a.png'));
        $this->assertSame('bots/2026/11/a.png', $bot->refresh()->avatar_public_id);

        $this->releaser->shouldReceive('release')->once()->with('bots/2026/11/a.png');
        $this->assertTrue($this->editor()->update($bot->id, null, 'bots/2026/11/b.png'));
        $this->assertSame('bots/2026/11/b.png', $bot->refresh()->avatar_public_id);
    }

    public function test_removing_the_avatar_releases_it(): void
    {
        $bot = $this->bot();
        $this->editor()->update($bot->id, null, 'bots/2026/11/a.png');

        $this->releaser->shouldReceive('release')->once()->with('bots/2026/11/a.png');
        $this->assertTrue($this->editor()->update($bot->id, null, null));
        $this->assertNull($bot->refresh()->avatar_public_id);
    }

    public function test_an_avatar_already_stored_is_kept_wherever_it_is(): void
    {
        $bot = $this->bot();
        // An avatar the account had before it was adopted
        $bot->forceFill(['avatar_public_id' => 'avatars/2026/10/old.png'])->saveQuietly();

        $this->assertTrue($this->editor()->update($bot->id, 'Heraldo', 'avatars/2026/10/old.png'));
        $this->assertSame('avatars/2026/10/old.png', $bot->refresh()->avatar_public_id);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function foreignAvatars(): array
    {
        return [
            'another folder' => ['events/2026/11/poster.png'],
            'a parent folder' => ['bots/../events/poster.png'],
            'the folder itself' => ['bots/'],
            'an absolute path' => ['/bots/2026/11/a.png'],
        ];
    }

    #[DataProvider('foreignAvatars')]
    public function test_a_new_avatar_outside_the_bots_folder_is_refused(string $path): void
    {
        $bot = $this->bot();

        try {
            $this->editor()->update($bot->id, 'Heraldo', $path);
            $this->fail('A foreign avatar was accepted');
        } catch (InvalidArgumentException) {
        }

        $bot->refresh();
        $this->assertNull($bot->avatar_public_id);
        $this->assertNull($bot->display_name);
    }

    public function test_people_unknown_and_malformed_ids_are_refused(): void
    {
        $person = UserModel::factory()->create(['display_name' => 'Persona']);

        $this->assertFalse($this->editor()->update($person->id, 'Heraldo', null));
        $this->assertFalse($this->editor()->update('6f1c1c7e-58a8-4b9b-9a3d-2a8f8c1d0e11', 'Heraldo', null));
        $this->assertFalse($this->editor()->update('not-a-uuid', 'Heraldo', null));

        $this->assertSame('Persona', $person->refresh()->display_name);
    }

    public function test_an_id_in_upper_case_finds_the_bot(): void
    {
        $bot = $this->bot();

        $this->assertTrue($this->editor()->update(strtoupper($bot->id), 'Heraldo', null));
        $this->assertSame('Heraldo', $bot->refresh()->display_name);
    }

    public function test_a_long_name_is_cut_to_the_column(): void
    {
        $bot = $this->bot();

        $this->editor()->update($bot->id, str_repeat('á', 300), null);

        $this->assertSame(255, mb_strlen((string) $bot->refresh()->display_name));
    }

    private function editor(): BotEditorInterface
    {
        return $this->app->make(BotEditorInterface::class);
    }

    private function bot(): UserModel
    {
        return UserModel::query()->withBots()->findOrFail($this->app->make(BotsInterface::class)->id('forum.publisher'));
    }
}
