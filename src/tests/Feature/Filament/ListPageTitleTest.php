<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\MenuItemResource\Pages\ListMenuItems;
use Tests\Support\Filament\GlobalSearch\ListLowercaseLabelFixtures;
use Tests\Support\Filament\GlobalSearch\LowercaseLabelFixtureResource;
use Tests\TestCase;

/**
 * Some resources write their plural label in lower case so it reads well inside a sentence. As a
 * heading (list title, breadcrumb, menu entry) it still starts with a capital letter (core#1091).
 */
final class ListPageTitleTest extends TestCase
{
    public function test_a_plural_label_in_lower_case_titles_its_list_with_a_capital(): void
    {
        $this->assertSame('Cosas de prueba', (new ListLowercaseLabelFixtures)->getTitle());
        $this->assertSame('Cosas de prueba', LowercaseLabelFixtureResource::getBreadcrumb());
        $this->assertSame('Cosas de prueba', LowercaseLabelFixtureResource::getNavigationLabel());
    }

    public function test_inside_a_sentence_the_plural_label_stays_as_written(): void
    {
        $this->assertSame('cosas de prueba', LowercaseLabelFixtureResource::getPluralModelLabel());
    }

    public function test_only_the_first_letter_changes(): void
    {
        app()->setLocale('es');

        $this->assertSame('Elementos de menú', (new ListMenuItems)->getTitle());
    }
}
