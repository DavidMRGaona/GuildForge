<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Forms\RichEditor\KnowledgeActionBlock;
use App\Filament\View\PrimaryFill;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/**
 * What the panel theme fills with the primary colour takes the shades of the main button, whose text
 * always reads (core#1108, ReadableButtonsTest).
 */
final class PrimaryFillTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string DEFAULT_COLOUR = '<style>:root{--panel-fill-bg:oklch(0.757 0.125 67.951);--panel-fill-text:oklch(0.292 0.063 64.784);--panel-fill-hover-bg:oklch(0.859 0.075 71.188);--panel-fill-hover-text:oklch(0.46 0.106 59.789);}'
        .':root.dark{--panel-fill-bg:oklch(0.54 0.126 58.888);--panel-fill-text:#fff;--panel-fill-hover-bg:oklch(0.46 0.106 59.789);--panel-fill-hover-text:#fff;}</style>';

    public function test_it_writes_the_shades_of_the_main_button_for_each_scheme(): void
    {
        FilamentColor::register(['primary' => Color::generateV3Palette('#D97706')]);

        $this->assertSame(self::DEFAULT_COLOUR, PrimaryFill::style());
    }

    public function test_every_panel_page_carries_them(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create())
            ->get('/admin')
            ->assertOk()
            ->assertSee(self::DEFAULT_COLOUR, false);
    }

    public function test_nothing_in_the_panel_writes_white_on_a_fixed_primary_shade(): void
    {
        $css = (string) file_get_contents(resource_path('css/filament/admin/theme.css'));
        $bar = (string) file_get_contents(resource_path('views/filament/components/topbar-actions.blade.php'));

        $this->assertSame(1, preg_match('/\.kb-prose a\.kb-action \{[^}]*background-color: var\(--panel-fill-bg\);\s*color: var\(--panel-fill-text\);/', $css));
        $this->assertSame(1, preg_match('/\.kb-prose a\.kb-action:hover \{\s*background-color: var\(--panel-fill-hover-bg\);\s*color: var\(--panel-fill-hover-text\);/', $css));
        $this->assertDoesNotMatchRegularExpression('/\bbg-primary-\d+[^"]*text-white/', $bar);
        $this->assertDoesNotMatchRegularExpression('/\bbg-primary-\d+[^"]*text-white/', KnowledgeActionBlock::toPreviewHtml([]));
    }
}
