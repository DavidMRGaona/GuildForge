<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Middleware;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\SystemErrors\Services\SystemErrorRecorderInterface;
use App\Filament\Auth\PanelLogin;
use App\Filament\Resources\ArticleResource;
use App\Filament\Resources\ArticleResource\Pages\EditArticle;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use ArrayObject;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Filament\SendsLivewireRequests;
use Tests\TestCase;

use function Livewire\on;

/**
 * What a Livewire request may ask of the server, more so without signing in (core#1351), and that
 * nobody working in the panel comes near it.
 */
final class LimitLivewireRequestsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use SendsLivewireRequests;

    private const string LIMITER = 'livewire-outsiders';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0']);
    }

    protected function tearDown(): void
    {
        TrustProxies::flushState();

        parent::tearDown();
    }

    public function test_a_request_carries_as_many_changes_as_the_limit_and_no_more(): void
    {
        config(['livewire.payload.max_updates' => 20]);
        $this->actingAs(UserModel::factory()->admin()->create());
        $snapshot = $this->snapshot(ArticleResource::getUrl('edit', ['record' => $this->article(['Text'])]), EditArticle::class);

        $this->update($snapshot, $this->changes(20))->assertOk();
        $this->update($snapshot, $this->changes(21))->assertBadRequest();
    }

    public function test_the_changes_of_every_component_count_together(): void
    {
        config(['livewire.payload.max_updates' => 20]);
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);
        $component = ['snapshot' => $snapshot, 'updates' => $this->changes(11), 'calls' => []];
        $this->actingAs(UserModel::factory()->admin()->create());

        $this->send([$component])->assertOk();
        $this->send([$component, $component])->assertBadRequest();
    }

    public function test_a_path_past_the_limit_is_refused_before_touching_the_component(): void
    {
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);
        /** @var ArrayObject<int, true> $hydrated */
        $hydrated = new ArrayObject;
        on('hydrate', static function () use ($hydrated): void {
            $hydrated->append(true);
        });

        $this->update($snapshot, ['data'.str_repeat('.a', $this->maxDepth()) => 'x'])->assertUnprocessable();
        $this->assertCount(0, $hydrated);

        $this->update($snapshot, ['data'.str_repeat('.a', $this->maxDepth() - 1) => 'x'])->assertOk();
        $this->assertCount(1, $hydrated);
    }

    public function test_somebody_who_has_not_signed_in_sends_far_less(): void
    {
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);
        $long = ['data.email' => str_repeat('a', 64 * 1024)];

        $this->update($snapshot, $long)->assertUnauthorized();
        $this->update($snapshot, ['data.email' => str_repeat('a', 1024)])->assertOk();

        $this->actingAs(UserModel::factory()->admin()->create());
        $this->update($snapshot, $long)->assertOk();
    }

    /** Told the same as with a request too large: nobody signing in gets near it */
    public function test_whoever_cannot_open_the_panel_changes_far_less(): void
    {
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);

        $this->update($snapshot, $this->changes(100))->assertOk();
        $this->update($snapshot, $this->changes(101))->assertUnauthorized();

        $this->actingAs(UserModel::factory()->create());
        $this->update($snapshot, $this->changes(100))->assertOk();
        $this->update($snapshot, $this->changes(101))->assertForbidden();

        $this->actingAs(UserModel::factory()->editor()->create());
        $this->update($snapshot, $this->changes(101))->assertOk();
    }

    public function test_an_account_that_cannot_open_the_panel_sends_as_little(): void
    {
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);
        $this->actingAs(UserModel::factory()->create());

        $this->update($snapshot, ['data.email' => str_repeat('a', 64 * 1024)])->assertForbidden();
        $this->update($snapshot, ['data.email' => str_repeat('a', 1024)])->assertOk();
    }

    /**
     * Somebody writing for long saves once the session is over, a short text or a long one: they are told
     * that, and saving again on the same page after signing in elsewhere keeps what they wrote.
     */
    #[DataProvider('lengths')]
    public function test_a_text_written_past_the_session_is_saved_after_signing_in_again(int $length): void
    {
        $this->mock(SystemErrorRecorderInterface::class, static function (MockInterface $recorder): void {
            $recorder->shouldNotReceive('reported');
        });
        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        $article = $this->article(['original-word']);
        $snapshot = $this->snapshot(ArticleResource::getUrl('edit', ['record' => $article]), EditArticle::class);
        $written = [$this->pathOf('original-word', $snapshot) => str_repeat('b', $length)];

        $this->signOut();
        $this->update($snapshot, $written, 'save')->assertUnauthorized();
        $this->assertStringContainsString('original-word', (string) $article->fresh()?->content);

        $this->actingAs($admin);
        $this->update($snapshot, $written, 'save')->assertOk();
        $this->assertStringContainsString(str_repeat('b', $length), (string) $article->fresh()?->content);
    }

    #[DataProvider('lengths')]
    public function test_somebody_who_lost_the_access_with_a_page_open_is_told_so(int $length): void
    {
        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        $article = $this->article(['original-word']);
        $snapshot = $this->snapshot(ArticleResource::getUrl('edit', ['record' => $article]), EditArticle::class);

        $this->signOut();
        $this->actingAs(UserModel::factory()->create());
        $this->update($snapshot, [$this->pathOf('original-word', $snapshot) => str_repeat('b', $length)], 'save')->assertForbidden();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function lengths(): iterable
    {
        yield 'a short text' => [20];
        yield 'one longer than a request without access may be' => [70 * 1024];
    }

    /** It never passes for a request with too many changes, nor for somebody without access */
    public function test_an_access_that_cannot_be_checked_is_an_error_of_the_site(): void
    {
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);
        $this->mock(AuthorizationServiceInterface::class, static function (MockInterface $authorization): void {
            $authorization->shouldReceive('can')->andThrow(new RuntimeException('down'));
        });

        $this->actingAs(UserModel::factory()->create());
        $this->update($snapshot, ['data.email' => str_repeat('a', 64 * 1024)])->assertInternalServerError();
    }

    public function test_a_page_too_large_for_livewire_is_not_an_error_of_the_site(): void
    {
        $this->mock(SystemErrorRecorderInterface::class, static function (MockInterface $recorder): void {
            $recorder->shouldNotReceive('reported');
        });
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);
        $this->actingAs(UserModel::factory()->admin()->create());

        $this->update($snapshot, ['data.email' => str_repeat('a', 1024 * 1024)])->assertStatus(413);
    }

    public function test_the_limits_can_be_switched_off(): void
    {
        config(['livewire.payload.max_updates' => null, 'livewire.payload.outsider_max_size' => null, 'livewire.payload.outsider_max_updates' => null]);
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);

        $this->update($snapshot, [...$this->changes(2001), 'data.email' => str_repeat('a', 64 * 1024)])->assertOk();
    }

    public function test_the_livewire_address_counts_the_requests_of_whoever_has_not_signed_in(): void
    {
        $this->shortenLimit(2);
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);

        $this->update($snapshot, [])->assertOk();
        $this->update($snapshot, [])->assertOk();
        $this->update($snapshot, [])->assertTooManyRequests()->assertHeader('Retry-After');
        // Without JSON, as the browser asks: Livewire shows this page over the form
        $this->call('POST', Livewire::getUpdateUri(), server: ['HTTP_X_LIVEWIRE' => 'true', 'CONTENT_TYPE' => 'application/json'], content: '{}')
            ->assertTooManyRequests()->assertSee('Espera un poco y vuelve a intentarlo');

        // Somebody else, from another address, is not held back
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->update($snapshot, [])->assertOk();
    }

    public function test_a_refused_request_counts_too(): void
    {
        $this->shortenLimit(1);
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);

        $this->update($snapshot, ['data.email' => str_repeat('a', 64 * 1024)])->assertUnauthorized();
        $this->update($snapshot, [])->assertTooManyRequests();
    }

    /** Seen in the answer: Laravel leaves a request uncounted only when the limiter says so in its own way */
    public function test_whoever_works_in_the_panel_is_not_counted(): void
    {
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);
        $this->update($snapshot, [])->assertOk()->assertHeader('X-RateLimit-Limit', '120');

        $this->actingAs(UserModel::factory()->editor()->create());
        $this->update($snapshot, [])->assertOk()->assertHeaderMissing('X-RateLimit-Limit');
    }

    /** By account, and by address so many accounts of one person do not add up; apart from the guests' count */
    public function test_an_account_that_cannot_open_the_panel_is_counted_by_account_and_address(): void
    {
        $limits = $this->limitsFor($this->requestOf(UserModel::factory()->create()));
        $another = $this->limitsFor($this->requestOf(UserModel::factory()->create()));
        $guest = $this->limitsFor(Request::create('/'));

        $this->assertSame([120, 120], array_column($limits, 'maxAttempts'));
        $this->assertNotSame($limits[0]->key, $another[0]->key);
        $this->assertSame($limits[1]->key, $another[1]->key);
        $this->assertSame([120], array_column($guest, 'maxAttempts'));
        $this->assertNotContains($guest[0]->key, array_column($limits, 'key'));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function addresses(): iterable
    {
        yield 'two IPv4 addresses' => ['203.0.113.5', '203.0.113.6', false];
        yield 'one IPv6 line, which hands out as many addresses as it likes' => ['2001:db8:1:2::5', '2001:db8:1:2:aaaa::1', true];
        yield 'two IPv6 lines' => ['2001:db8:1:2::5', '2001:db8:1:3::5', false];
        yield 'an IPv4 address written as IPv6' => ['203.0.113.5', '::ffff:203.0.113.5', true];
        yield 'two IPv4 addresses written as IPv6' => ['::ffff:203.0.113.5', '::ffff:203.0.113.6', false];
    }

    #[DataProvider('addresses')]
    public function test_requests_are_counted_per_line(string $one, string $another, bool $together): void
    {
        $keys = array_map(fn (string $address): string => $this->limitsFor(Request::create('/', server: ['REMOTE_ADDR' => $address]))[0]->key, [$one, $another]);

        $this->assertSame($together, $keys[0] === $keys[1]);
    }

    /**
     * How the address is found behind proxies: what an installation has to get right, or every
     * visitor shares one count.
     *
     * @return iterable<string, array{string|list<string>, string, bool}>
     */
    public static function proxies(): iterable
    {
        yield 'one proxy, trusting whoever calls' => ['*', '%s', true];
        yield 'two proxies, trusting whoever calls' => ['*', '%s, 192.0.2.10', false];
        yield 'two proxies, both listed' => [['10.0.0.1', '192.0.2.0/24'], '%s, 192.0.2.10', true];
        yield 'one proxy that is not trusted' => [['10.9.9.9'], '%s', false];
    }

    /**
     * @param  string|list<string>  $trusted
     */
    #[DataProvider('proxies')]
    public function test_visitors_behind_proxies_are_told_apart_when_every_proxy_is_trusted(string|array $trusted, string $forwarded, bool $apart): void
    {
        $this->shortenLimit(1);
        TrustProxies::at($trusted);
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);
        $from = fn (string $visitor): TestResponse => $this
            ->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => sprintf($forwarded, $visitor)])
            ->update($snapshot, []);

        $from('203.0.113.5')->assertOk();
        $from('203.0.113.6')->assertStatus($apart ? 200 : 429);
    }

    /** Moving a block of a long text is one change per block it goes past, when they are all alike */
    public function test_moving_a_paragraph_of_a_long_text_saves_it(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $paragraphs = array_map(static fn (int $number): string => "Paragraph {$number}: ".str_repeat('some words of a long text ', 8), range(1, 900));
        $article = $this->article($paragraphs);
        $snapshot = $this->snapshot(ArticleResource::getUrl('edit', ['record' => $article]), EditArticle::class);

        // The second one goes to the end
        $moved = [$paragraphs[0], ...array_slice($paragraphs, 2), $paragraphs[1]];
        $updates = [];
        $path = $this->pathOf(trim($paragraphs[0]), $snapshot);
        foreach ($moved as $index => $text) {
            if ($index > 0) {
                $updates[(string) preg_replace('/\.0(?=\.content\.0\.text$)/', ".{$index}", $path)] = trim($text);
            }
        }
        $this->assertCount(899, $updates);

        $this->update($snapshot, $updates, 'save')->assertOk();

        $saved = strip_tags(str_replace('</p>', "</p>\n", (string) $article->fresh()?->content));
        $this->assertSame(array_map(trim(...), $moved), array_values(array_filter(array_map(trim(...), explode("\n", $saved)))));
    }

    /**
     * With headings in between, each block it goes past that is of another kind is three changes (kind,
     * attributes and text), as the browser sends them.
     */
    public function test_moving_a_paragraph_of_a_long_text_with_headings_saves_it(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $blocks = array_map(static fn (int $number): array => [$number % 5 === 0 ? 'heading' : 'paragraph', "Block {$number} of the text"], range(0, 1000));
        $article = $this->article(['first-word']);
        $article->update(['content' => implode('', array_map(static fn (array $block): string => $block[0] === 'heading' ? "<h2>{$block[1]}</h2>" : "<p>{$block[1]}</p>", $blocks))]);
        $snapshot = $this->snapshot(ArticleResource::getUrl('edit', ['record' => $article]), EditArticle::class);
        $content = (string) preg_replace('/\.0\.content\.0\.text$/', '', $this->pathOf($blocks[0][1], $snapshot));

        $moved = [$blocks[0], ...array_slice($blocks, 2), $blocks[1]];
        $updates = [];
        foreach ($moved as $index => [$type, $text]) {
            if ($type !== $blocks[$index][0]) {
                $updates["{$content}.{$index}.type"] = $type;
                $updates["{$content}.{$index}.attrs"] = $type === 'heading' ? ['textAlign' => 'start', 'level' => 2] : ['textAlign' => 'start'];
            }
            if ($text !== $blocks[$index][1]) {
                $updates["{$content}.{$index}.content.0.text"] = $text;
            }
        }
        $this->assertGreaterThan(1750, count($updates));

        $this->update($snapshot, $updates, 'save')->assertOk();

        preg_match_all('/<(h2|p)[^>]*>([^<]*)</', (string) $article->fresh()?->content, $saved, PREG_SET_ORDER);
        $this->assertSame($moved, array_map(static fn (array $block): array => [$block[1] === 'h2' ? 'heading' : 'paragraph', $block[2]], $saved));
    }

    public function test_an_image_can_still_be_uploaded(): void
    {
        Storage::fake('images');
        // Where Livewire keeps an upload meanwhile, in tests
        Storage::fake('tmp-for-tests');
        $this->actingAs(UserModel::factory()->admin()->create());
        $snapshot = $this->snapshot(ArticleResource::getUrl('edit', ['record' => $this->article(['Text'])]), EditArticle::class);
        $field = 'data.featured_image_public_id.3f0a7c3e-8a44-4a4e-9d0f-0d6b0c6f3c11';
        $image = UploadedFile::fake()->image('photo.jpg', 40, 30);

        $started = $this->update($snapshot, [], '_startUpload', [$field, [['name' => 'photo.jpg', 'size' => $image->getSize(), 'type' => 'image/jpeg']], false])->assertOk();
        $url = $started->json('components.0.effects.dispatches.0.params.url');
        $this->assertIsString($url);
        $paths = $this->post($url, ['files' => [$image]], ['Accept' => 'application/json'])->assertOk()->json('paths');

        $finished = $this->update($snapshot, [], '_finishUpload', [$field, $paths, false])->assertOk();
        $this->assertContains('upload:finished', array_column((array) $finished->json('components.0.effects.dispatches'), 'name'));
    }

    public function test_the_panel_explains_every_refusal(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        $page = Livewire::test(EditArticle::class, ['record' => $this->article(['Text'])->getKey()])->instance();
        $this->assertInstanceOf(EditArticle::class, $page);

        $titles = array_map(static fn (array $notification): ?string => $notification['title'], $page->getErrorNotifications());
        $this->assertSame('Hay demasiados cambios a la vez', $titles[400] ?? null);
        $this->assertSame('Tu sesión ha caducado', $titles[401] ?? null);
        $this->assertSame('No tienes permiso para hacer esto', $titles[403] ?? null);
        $this->assertSame('La página tiene demasiado contenido', $titles[413] ?? null);
        $this->assertSame('Demasiadas peticiones seguidas', $titles[429] ?? null);
    }

    /**
     * @return array<string, int>
     */
    private function changes(int $count): array
    {
        $changes = [];
        foreach (range(1, $count) as $number) {
            $changes["data.k{$number}"] = 1;
        }

        return $changes;
    }

    /**
     * @param  list<array<string, mixed>>  $components
     * @return TestResponse<Response>
     */
    private function send(array $components): TestResponse
    {
        return $this->withHeaders(['X-Livewire' => 'true'])->postJson(Livewire::getUpdateUri(), ['components' => $components]);
    }

    private function maxDepth(): int
    {
        $depth = config('livewire.payload.max_nesting_depth');
        $this->assertIsInt($depth);

        return $depth;
    }

    /** The same count with fewer requests */
    private function shortenLimit(int $requests): void
    {
        $limiter = RateLimiter::limiter(self::LIMITER);
        $this->assertNotNull($limiter);
        RateLimiter::for(self::LIMITER, static function (Request $request) use ($limiter, $requests): array {
            $limits = Arr::wrap($limiter($request));
            foreach ($limits as $limit) {
                $limit->maxAttempts = $requests;
            }

            return $limits;
        });
    }

    /**
     * @return list<Limit>
     */
    private function limitsFor(Request $request): array
    {
        $limiter = RateLimiter::limiter(self::LIMITER);
        $this->assertNotNull($limiter);

        return array_values(Arr::wrap($limiter($request)));
    }

    private function requestOf(UserModel $user): Request
    {
        $request = Request::create('/');
        $request->setUserResolver(static fn (): UserModel => $user);

        return $request;
    }

    private function signOut(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    /**
     * @param  list<string>  $paragraphs
     */
    private function article(array $paragraphs): ArticleModel
    {
        $article = ArticleModel::factory()->create(['content' => '<p>'.implode('</p><p>', array_map(trim(...), $paragraphs)).'</p>']);
        $article->tags()->attach(TagModel::factory()->forArticles()->create());

        return $article;
    }
}
