<?php

declare(strict_types=1);

namespace Tests\Feature\Impersonation;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Filament\Resources\ArticleResource;
use App\Filament\Resources\ArticleResource\Pages\EditArticle;
use App\Infrastructure\Impersonation\SafetyNet\ImpersonationSafetyNet;
use App\Infrastructure\Impersonation\SafetyNet\RolledBackTransaction;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Database\Seeders\RolesSeeder;
use Filament\Livewire\Notifications;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The panel's notices while an impersonation lasts (core#1275). Filament hands them over in two
 * requests: the one that sends the notice leaves it stored, and the browser asks for it in
 * another. assertNotified() reads it in the same process, so it never sees one that is lost in
 * between: here every request starts as a new process does, with what the session and the
 * database kept and nothing else.
 */
final class PanelNoticesWhileImpersonatingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private UserModel $admin;

    private UserModel $editor;

    private ArticleModel $article;

    private TagModel $category;

    /** @var array<string, mixed> Configuration a new process starts with */
    private array $freshConfig = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The production store: inside the rolled back transaction, unlike the array store
        config()->set('cache.default', 'database');
        $this->freshConfig = ['cache' => config('cache'), 'filament' => config('filament')];

        $this->seed(RolesSeeder::class);
        $this->admin = UserModel::factory()->admin()->create();
        $this->editor = UserModel::factory()->editor()->create(['display_name' => 'Marta']);
        $this->article = ArticleModel::factory()->create(['title' => 'Original title', 'author_id' => $this->editor->id]);
        $this->category = TagModel::factory()->forArticles()->create();
    }

    /**
     * @return array<string, array{ImpersonationMode}>
     */
    public static function modes(): array
    {
        return [
            'read only' => [ImpersonationMode::ReadOnly],
            'simulate' => [ImpersonationMode::Simulate],
        ];
    }

    public function test_the_notice_shows_with_the_own_account(): void
    {
        $this->actingAs($this->editor);

        $this->assertSame([$this->savedNotice()], $this->noticesAfterSaving());
    }

    #[DataProvider('modes')]
    public function test_the_notice_shows_once_while_impersonating(ImpersonationMode $mode): void
    {
        $this->impersonate($mode);
        $expected = $mode === ImpersonationMode::ReadOnly ? $this->refusedNotice('Marta') : $this->savedNotice();

        $page = $this->openEditPage();
        $answer = $this->save($page);

        $this->assertSame([$expected], $this->pullNotices($page, $answer));
        $this->assertSame([], $this->pullNotices($page, $answer));
    }

    public function test_the_notice_shows_while_viewing_as_roles(): void
    {
        $role = RoleModel::query()->where('name', 'editor')->firstOrFail();
        $this->actingAs($this->admin);
        $this->app->make(ImpersonationServiceInterface::class)->startWithRoles($this->admin, [$role->id], ImpersonationMode::Simulate);
        $this->app->make('session.store')->save();

        $this->assertSame([$this->savedNotice()], $this->noticesAfterSaving());
    }

    /** After a redirect the next page brings the notice drawn, without another request */
    public function test_the_notice_shows_on_the_next_page_opened(): void
    {
        $this->impersonate(ImpersonationMode::Simulate);
        $this->save($this->openEditPage());

        $this->assertSame([$this->savedNotice()], $this->noticesDrawnIn($this->openEditPage()));
        $this->assertSame([], $this->noticesDrawnIn($this->openEditPage()));
    }

    #[DataProvider('modes')]
    public function test_no_notice_reaches_the_shared_cache(ImpersonationMode $mode): void
    {
        $this->impersonate($mode);

        $page = $this->openEditPage();
        $answer = $this->save($page);
        $this->assertSame(0, DB::table('cache')->where('key', 'like', '%filament:notifications%')->count());

        $this->pullNotices($page, $answer);
        $this->assertSame(0, DB::table('cache')->where('key', 'like', '%filament:notifications%')->count());
    }

    public function test_a_notice_left_unseen_goes_with_the_impersonation(): void
    {
        $this->impersonate(ImpersonationMode::Simulate);
        $this->save($this->openEditPage());

        $this->asANewProcess();
        $this->post(route('impersonation.stop'))->assertRedirect();

        $this->assertSame([], $this->noticesDrawnIn($this->openEditPage()));

        $this->impersonate(ImpersonationMode::Simulate);
        $this->assertSame([], $this->noticesDrawnIn($this->openEditPage()));
    }

    private function impersonate(ImpersonationMode $mode): void
    {
        $this->actingAs($this->admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($this->admin, $this->editor, $mode);
        $this->app->make('session.store')->save();
    }

    private function savedNotice(): string
    {
        return __('filament-panels::resources/pages/edit-record.notifications.saved.title');
    }

    private function refusedNotice(string $name): string
    {
        return __('filament.impersonation_read_only.refused', ['name' => $name]);
    }

    /**
     * @return list<string>
     */
    private function noticesAfterSaving(): array
    {
        $page = $this->openEditPage();

        return $this->pullNotices($page, $this->save($page));
    }

    /** As a browser opens a page: only then does the page bring the notices waiting */
    private function openEditPage(): string
    {
        $this->asANewProcess();

        return (string) $this->withHeaders(['Sec-Fetch-Dest' => 'document'])
            ->get(ArticleResource::getUrl('edit', ['record' => $this->article]))
            ->assertOk()
            ->getContent();
    }

    /**
     * @return TestResponse<Response>
     */
    private function save(string $page): TestResponse
    {
        return $this->callComponent($page, EditArticle::class, 'save', [
            'data.title' => 'Changed title',
            'data.category_id' => $this->category->id,
        ]);
    }

    /**
     * What the browser does after an answer: it asks for the notices only when the answer says
     * there are some, with the batch the answer names, if any.
     *
     * @param  TestResponse<Response>  $answer
     * @return list<string> Their titles
     */
    private function pullNotices(string $page, TestResponse $answer): array
    {
        if ($answer->json('filamentNotifications') !== true) {
            return [];
        }

        $batches = array_filter([$answer->json('filamentNotificationBatch')]);
        $response = $this->callComponent($page, Notifications::class, 'pullNotifications', params: [$batches]);

        return $this->titlesIn((string) $response->json('components.0.snapshot'));
    }

    /**
     * @return list<string>
     */
    private function noticesDrawnIn(string $page): array
    {
        return $this->titlesIn($this->snapshotOf($page, Notifications::class));
    }

    /**
     * @return list<string>
     */
    private function titlesIn(string $snapshot): array
    {
        $titles = [];
        foreach ((array) data_get(json_decode($snapshot, true), 'data.notifications.0') as $notice) {
            // Livewire wraps nested arrays as [value, metadata]
            $title = data_get($notice, 'title') ?? data_get($notice, '0.title');
            $this->assertIsString($title, 'A notice without a title: '.json_encode($notice));
            $titles[] = $title;
        }

        return $titles;
    }

    /**
     * @param  array<string, mixed>  $updates
     * @param  list<mixed>  $params
     * @return TestResponse<Response>
     */
    private function callComponent(string $page, string $component, string $method, array $updates = [], array $params = []): TestResponse
    {
        $this->asANewProcess();

        return $this->withCredentials()->withHeaders(['X-Livewire' => 'true'])->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => $this->snapshotOf($page, $component),
                'updates' => $updates,
                'calls' => [['path' => '', 'method' => $method, 'params' => $params]],
            ]],
        ])->assertOk();
    }

    private function snapshotOf(string $page, string $component): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', $page, $matches);

        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES);

            if (data_get(json_decode($snapshot, true), 'memo.name') === $component) {
                return $snapshot;
            }
        }

        $this->fail("The page has no component {$component}");
    }

    /**
     * PHP-FPM runs one request per process: what the safety net changed is gone, and of the
     * session only what was saved in time comes back.
     */
    private function asANewProcess(): void
    {
        $this->flushHeaders();

        $session = $this->app->make('session.store');
        $session->flush();
        $this->withCookie((string) config('session.cookie'), $session->getId());

        foreach ($this->freshConfig as $key => $value) {
            config()->set($key, $value);
        }

        foreach ([ImpersonationSafetyNet::class, RolledBackTransaction::class, 'cache', 'cache.store'] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
        Cache::clearResolvedInstance('cache');
        $this->app->forgetScopedInstances();
    }
}
