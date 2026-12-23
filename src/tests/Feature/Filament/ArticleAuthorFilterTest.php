<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\ArticleResource;
use App\Filament\Resources\ArticleResource\Pages\EditArticle;
use App\Filament\Resources\ArticleResource\Pages\ListArticles;
use App\Filament\Widgets\RecentArticlesWidget;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Users may have no display name: the article list and its author filter must fall back to the name.
 */
final class ArticleAuthorFilterTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_article_list_renders_when_an_author_has_no_display_name(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $author = UserModel::factory()->create(['name' => 'Sin alias', 'display_name' => null]);
        ArticleModel::factory()->create(['author_id' => $author->id]);

        $this->get(ArticleResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Sin alias');
    }

    public function test_article_list_renders_when_the_account_of_an_author_is_deactivated(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $author = UserModel::factory()->create(['name' => 'Cuenta de Ana', 'display_name' => 'Ana de baja']);
        ArticleModel::factory()->create(['author_id' => $author->id]);
        $author->delete();

        $this->get(ArticleResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Ana de baja');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_an_article_whose_author_is_gone_is_saved_with_the_same_author(bool $bot): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        [$article, $author] = $this->articleOfAnAuthorWhoLeft($bot);

        Livewire::test(EditArticle::class, ['record' => $article->getKey()])
            ->fillForm(['title' => 'Título corregido'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Título corregido', $article->refresh()->title);
        $this->assertSame($author->id, $article->author_id);
    }

    public function test_the_author_field_names_a_deactivated_account(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        [$article] = $this->articleOfAnAuthorWhoLeft();

        Livewire::test(EditArticle::class, ['record' => $article->getKey()])
            ->assertSee('Ana de baja (cuenta desactivada)');
    }

    public function test_a_deactivated_account_cannot_sign_another_article(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        [, $author] = $this->articleOfAnAuthorWhoLeft();
        $other = $this->article(UserModel::factory()->create());

        Livewire::test(EditArticle::class, ['record' => $other->getKey()])
            ->fillForm(['author_id' => $author->id])
            ->call('save')
            ->assertHasFormErrors(['author_id']);
    }

    public function test_the_list_sorts_by_the_name_it_shows(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        [$middle] = $this->articleOfAnAuthorWhoLeft();
        $last = $this->article(UserModel::factory()->create(['name' => 'Zoe', 'display_name' => null]));
        $first = $this->article(UserModel::factory()->create(['name' => 'Zacarías', 'display_name' => 'Aarón']));

        Livewire::test(ListArticles::class)
            ->sortTable('author.display_name')
            ->assertCanSeeTableRecords([$first, $middle, $last], inOrder: true)
            ->sortTable('author.display_name', 'desc')
            ->assertCanSeeTableRecords([$last, $middle, $first], inOrder: true);
    }

    public function test_the_dashboard_names_the_author_who_left(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        [$article] = $this->articleOfAnAuthorWhoLeft();
        $article->update(['is_published' => true, 'published_at' => now()]);

        Livewire::test(RecentArticlesWidget::class)
            ->assertTableColumnStateSet('author.display_name', 'Ana de baja', $article);
    }

    public function test_article_list_renders_when_a_bot_signs(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());
        $bot = UserModel::factory()->create();
        ArticleModel::factory()->create(['author_id' => $bot->id, 'title' => 'Firmado por un bot']);
        UserModel::query()->whereKey($bot->id)->toBase()->update(['bot_key' => 'core.test']);

        $this->get(ArticleResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Firmado por un bot');
    }

    /**
     * @return array{ArticleModel, UserModel}
     */
    private function articleOfAnAuthorWhoLeft(bool $bot = false): array
    {
        $author = UserModel::factory()->create(['name' => 'Cuenta de Ana', 'display_name' => 'Ana de baja']);
        $article = $this->article($author);
        $bot
            ? UserModel::query()->whereKey($author->id)->toBase()->update(['bot_key' => 'core.test'])
            : $author->delete();

        return [$article, $author];
    }

    private function article(UserModel $author): ArticleModel
    {
        $article = ArticleModel::factory()->create(['author_id' => $author->id]);
        $article->tags()->attach(TagModel::factory()->create(['parent_id' => null, 'applies_to' => ['articles']]));

        return $article;
    }
}
