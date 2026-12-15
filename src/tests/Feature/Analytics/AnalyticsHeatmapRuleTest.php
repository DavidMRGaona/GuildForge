<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Infrastructure\Analytics\AnalyticsHeatmapRule;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pages that may carry a heatmap (core#942): Umami's recorder keeps whole addresses, so never one
 * that names somebody or something secret.
 */
final class AnalyticsHeatmapRuleTest extends TestCase
{
    private function refusal(string $path): ?string
    {
        $pattern = AnalyticsPathPattern::tryFrom($path);
        $this->assertNotNull($pattern);

        return app(AnalyticsHeatmapRule::class)->refusal($pattern);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function publicPages(): array
    {
        return [
            'home' => ['/'],
            'events' => ['/eventos'],
            'every event' => ['/eventos/*'],
            'an event by its slug' => ['/eventos/campeonato-de-primavera'],
            'articles' => ['/articulos/*'],
        ];
    }

    #[DataProvider('publicPages')]
    public function test_public_pages_may_carry_one(string $path): void
    {
        $this->assertNull($this->refusal($path));
    }

    public function test_never_a_public_profile(): void
    {
        $this->assertSame(AnalyticsHeatmapRule::GROUPED, $this->refusal('/miembros/*'));
        $this->assertSame(AnalyticsHeatmapRule::GROUPED, $this->refusal('/miembros/ana-garcia'));
    }

    public function test_never_a_page_that_is_never_measured(): void
    {
        $this->assertSame(AnalyticsHeatmapRule::EXCLUDED, $this->refusal('/perfil'));
        $this->assertSame(AnalyticsHeatmapRule::EXCLUDED, $this->refusal('/mensajes/*'));
        // The mail links name the account
        $this->assertSame(AnalyticsHeatmapRule::EXCLUDED, $this->refusal('/correos/*'));
        // Everything covers everything
        $this->assertNotNull($this->refusal('/*'));
    }

    public function test_never_a_segment_that_looks_like_an_id_or_a_token(): void
    {
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/eventos/0190a8d2-7c1e-7cc4-9f3e-0123456789ab'));
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/descargas/'.str_repeat('a1', 16)));
    }

    public function test_never_a_prefix_over_pages_addressed_by_an_id(): void
    {
        Route::get('/fichas/{token}', static fn (): string => 'x');
        Route::get('/socios/{member}', static fn (UserModel $member): string => $member->id);
        Route::get('/codigos/{reference}', static fn (): string => 'x')->where('reference', '[0-9]+');
        Route::get('/mesas/{table:slug}', static fn (): string => 'x');

        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/fichas/*'));
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/socios/*'));
        $this->assertSame(AnalyticsHeatmapRule::IDENTIFIER, $this->refusal('/codigos/*'));
        // Bound by a slug: words, not an id
        $this->assertNull($this->refusal('/mesas/*'));
        // Only the page itself, never what hangs from it
        $this->assertNull($this->refusal('/socios'));
    }
}
