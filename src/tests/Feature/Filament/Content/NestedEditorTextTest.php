<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Content;

use App\Application\Footer\Services\FooterLayoutServiceInterface;
use App\Application\SystemErrors\Services\SystemErrorRecorderInterface;
use App\Domain\Footer\ValueObjects\FooterBlock;
use App\Domain\Footer\ValueObjects\FooterColumn;
use App\Domain\Footer\ValueObjects\FooterLayout;
use App\Filament\Auth\PanelLogin;
use App\Filament\Pages\Settings\FooterSettings;
use App\Filament\Resources\ArticleResource;
use App\Filament\Resources\ArticleResource\Pages\EditArticle;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Component;
use Livewire\Livewire;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The browser sends a corrected word as one update with its whole path inside the document
 * (data.content.content.0.content.0…text), so lists within lists soon reached Livewire's limit of
 * path depth and nothing was saved (core#1349). Setting the whole text from the server does not
 * show it: these tests send the browser's request, with the page's own snapshot.
 */
final class NestedEditorTextTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** As many as a word processor offers */
    private const int LIST_LEVELS = 9;

    private const string WORD = 'original-word';

    private const string LINK = 'https://example.com/original';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nestedTexts(): array
    {
        $deepest = self::nestedList(self::LIST_LEVELS);

        return [
            'one list' => [self::nestedList(1)],
            'a list within a list' => [self::nestedList(2)],
            'as many levels as a word processor' => [$deepest],
            'the same in a quote' => ["<blockquote>{$deepest}</blockquote>"],
            'the same in a table' => ["<table><tbody><tr><td>{$deepest}</td></tr></tbody></table>"],
        ];
    }

    #[DataProvider('nestedTexts')]
    public function test_correcting_a_word_of_a_nested_text_saves_the_article(string $html): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $article = $this->article($html);
        $snapshot = $this->snapshot(ArticleResource::getUrl('edit', ['record' => $article]), EditArticle::class);

        $this->update($snapshot, [$this->pathOf(self::WORD, $snapshot) => 'corrected-word'], 'save')->assertOk();

        $this->assertStringContainsString('corrected-word', (string) $article->fresh()?->content);
    }

    public function test_correcting_a_link_in_the_deepest_list_saves_the_article(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $article = $this->article('<table><tbody><tr><td>'.self::nestedList(self::LIST_LEVELS).'</td></tr></tbody></table>');
        $snapshot = $this->snapshot(ArticleResource::getUrl('edit', ['record' => $article]), EditArticle::class);

        $this->update($snapshot, [$this->pathOf(self::LINK, $snapshot) => 'https://example.com/corrected'], 'save')->assertOk();

        $this->assertStringContainsString('https://example.com/corrected', (string) $article->fresh()?->content);
    }

    /** The deepest editor of the panel: a block within a column within the form */
    public function test_correcting_a_nested_text_of_the_footer_saves_it(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $footer = $this->app->make(FooterLayoutServiceInterface::class);
        $footer->save(FooterLayout::of([
            new FooterColumn([new FooterBlock('core.text', null, ['content' => self::nestedList(self::LIST_LEVELS)])]),
        ]));
        $snapshot = $this->snapshot(FooterSettings::getUrl(), FooterSettings::class);

        $this->update($snapshot, [
            $this->pathOf(self::WORD, $snapshot) => 'corrected-word',
            $this->pathOf(self::LINK, $snapshot) => 'https://example.com/corrected',
        ], 'save')->assertOk();

        $content = $footer->layout()->columns[0]->blocks[0]->settings['content'] ?? null;
        $this->assertIsString($content);
        $this->assertStringContainsString('corrected-word', $content);
        $this->assertStringContainsString('https://example.com/corrected', $content);
    }

    /** The person is told what to change; it is their text, not a failure of the site */
    public function test_a_text_with_too_many_levels_is_refused_without_an_error_of_the_site(): void
    {
        $this->mock(SystemErrorRecorderInterface::class, static function (MockInterface $recorder): void {
            $recorder->shouldNotReceive('reported');
        });
        $this->actingAs(UserModel::factory()->admin()->create());
        $article = $this->article(self::nestedList(self::LIST_LEVELS + 4));
        $snapshot = $this->snapshot(ArticleResource::getUrl('edit', ['record' => $article]), EditArticle::class);

        $this->update($snapshot, [$this->pathOf(self::WORD, $snapshot) => 'corrected-word'], 'save')->assertUnprocessable();

        $this->assertStringContainsString(self::WORD, (string) $article->fresh()?->content);
    }

    public function test_the_panel_explains_a_text_with_too_many_levels(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        $page = Livewire::test(EditArticle::class, ['record' => $this->article('<p>Text</p>')->getKey()])->instance();
        $this->assertInstanceOf(EditArticle::class, $page);
        $notifications = $page->getErrorNotifications();

        $this->assertSame('El texto tiene demasiados niveles', $notifications[422]['title'] ?? null);
        $this->assertStringContainsString('lo que has escrito sigue aquí', (string) ($notifications[422]['body'] ?? ''));
    }

    /** Anybody can send a request to the sign-in form: the limit keeps protecting it */
    public function test_an_abusive_path_is_still_refused_to_a_guest(): void
    {
        $snapshot = $this->snapshot('/admin/login', PanelLogin::class);

        foreach ([100, 1000] as $depth) {
            $this->update($snapshot, ['data'.str_repeat('.0', $depth - 1) => 'x'])->assertUnprocessable();
        }
    }

    private static function nestedList(int $levels): string
    {
        $innermost = '<p>'.self::WORD.' <a href="'.self::LINK.'">link</a></p>';

        return str_repeat('<ul><li><p>Level</p>', $levels - 1)
            ."<ul><li>{$innermost}</li></ul>"
            .str_repeat('</li></ul>', $levels - 1);
    }

    private function article(string $html): ArticleModel
    {
        $article = ArticleModel::factory()->create(['content' => $html]);
        $article->tags()->attach(TagModel::factory()->forArticles()->create());

        return $article;
    }

    /**
     * @param  class-string<Component>  $component
     */
    private function snapshot(string $url, string $component): string
    {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $this->get($url)->assertOk()->getContent(), $matches);

        foreach ($matches[1] as $encoded) {
            $snapshot = html_entity_decode($encoded, ENT_QUOTES);
            $decoded = json_decode($snapshot, true);

            if (is_array($decoded) && is_array($decoded['memo'] ?? null) && ($decoded['memo']['name'] ?? null) === app('livewire.factory')->resolveComponentName($component)) {
                return $snapshot;
            }
        }

        $this->fail("The page has no {$component} component");
    }

    /** The path the browser gives a value: where it is in the page's data */
    private function pathOf(string $value, string $snapshot): string
    {
        $decoded = json_decode($snapshot, true);
        $path = is_array($decoded) ? $this->search($value, $decoded['data'] ?? null) : null;

        return $path ?? $this->fail("The page's data does not hold {$value}");
    }

    private function search(string $value, mixed $data): ?string
    {
        // Livewire sends an array as [its values, {"s": "arr"}]
        if (is_array($data) && array_is_list($data) && count($data) === 2 && is_array($data[1]) && isset($data[1]['s'])) {
            $data = $data[0];
        }

        if (! is_array($data)) {
            return null;
        }

        foreach ($data as $key => $child) {
            if (is_string($child) && trim($child) === $value) {
                return (string) $key;
            }

            $path = $this->search($value, $child);

            if ($path !== null) {
                return "{$key}.{$path}";
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $updates
     * @return TestResponse<Response>
     */
    private function update(string $snapshot, array $updates, ?string $method = null): TestResponse
    {
        return $this->withHeaders(['X-Livewire' => 'true'])->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => $updates,
                'calls' => $method === null ? [] : [['path' => '', 'method' => $method, 'params' => []]],
            ]],
        ]);
    }
}
