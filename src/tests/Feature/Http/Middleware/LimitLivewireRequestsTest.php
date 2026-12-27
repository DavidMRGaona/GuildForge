<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Middleware;

use App\Filament\Auth\PanelLogin;
use App\Filament\Resources\ArticleResource;
use App\Filament\Resources\ArticleResource\Pages\EditArticle;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use ArrayObject;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Cache\RateLimiting\Unlimited;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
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

    private const string LIMITER = 'livewire-guests';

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
        $this->update($snapshot, $this->changes(21))->assertStatus(413);
    }

    public function test_the_changes_of_every_component_count_together(): void
    {
        config(['livewire.payload.max_updates' => 20]);
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);
        $component = ['snapshot' => $snapshot, 'updates' => $this->changes(11), 'calls' => []];

        $this->send([$component])->assertOk();
        $this->send([$component, $component])->assertStatus(413);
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

        $this->update($snapshot, $long)->assertStatus(413);
        $this->update($snapshot, ['data.email' => str_repeat('a', 1024)])->assertOk();

        $this->actingAs(UserModel::factory()->admin()->create());
        $this->update($snapshot, $long)->assertOk();
    }

    public function test_the_limits_can_be_switched_off(): void
    {
        config(['livewire.payload.max_updates' => null, 'livewire.payload.guest_max_size' => null]);
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);

        $this->update($snapshot, [...$this->changes(1001), 'data.email' => str_repeat('a', 64 * 1024)])->assertOk();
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

        $this->update($snapshot, ['data.email' => str_repeat('a', 64 * 1024)])->assertStatus(413);
        $this->update($snapshot, [])->assertTooManyRequests();
    }

    public function test_whoever_has_signed_in_is_not_counted(): void
    {
        $request = Request::create('/');
        $request->setUserResolver(static fn (): UserModel => new UserModel);

        $this->assertInstanceOf(Unlimited::class, $this->limitFor($request));
        $this->assertSame(120, $this->limitFor(Request::create('/'))->maxAttempts);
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
        $keys = array_map(fn (string $address): string => $this->limitFor(Request::create('/', server: ['REMOTE_ADDR' => $address]))->key, [$one, $another]);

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

    /** The largest change a browser sends is moving a block of a long text: one change per block after it */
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

    public function test_the_panel_explains_a_request_with_too_many_changes(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        $page = Livewire::test(EditArticle::class, ['record' => $this->article(['Text'])->getKey()])->instance();
        $this->assertInstanceOf(EditArticle::class, $page);

        $this->assertSame('Hay demasiados cambios a la vez', $page->getErrorNotifications()[413]['title'] ?? null);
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
        RateLimiter::for(self::LIMITER, static function (Request $request) use ($limiter, $requests): Limit {
            $limit = $limiter($request);
            $limit->maxAttempts = $requests;

            return $limit;
        });
    }

    private function limitFor(Request $request): Limit
    {
        $limiter = RateLimiter::limiter(self::LIMITER);
        $this->assertNotNull($limiter);
        $limit = $limiter($request);
        $this->assertInstanceOf(Limit::class, $limit);

        return $limit;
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
