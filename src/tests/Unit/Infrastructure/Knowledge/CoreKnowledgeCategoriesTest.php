<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Knowledge;

use App\Domain\Knowledge\Entities\KnowledgeCategory;
use App\Domain\Knowledge\Enums\GuideAudience;
use App\Infrastructure\Knowledge\Catalog\CoreKnowledgeCategories;
use Tests\TestCase;

final class CoreKnowledgeCategoriesTest extends TestCase
{
    public function test_the_association_category_is_a_core_panel_category_after_activities(): void
    {
        $categories = $this->byId();

        $this->assertArrayHasKey('association', $categories);
        $association = $categories['association'];

        $this->assertNull($association->module);
        $this->assertSame(GuideAudience::Panel, $association->audience);
        $this->assertSame('knowledge.categories.association', $association->labelKey);
        $this->assertGreaterThan($categories['activities']->order, $association->order);
    }

    public function test_every_core_category_has_a_unique_order(): void
    {
        $orders = array_map(
            static fn (KnowledgeCategory $category): int => $category->order,
            CoreKnowledgeCategories::all(),
        );

        $this->assertSame($orders, array_values(array_unique($orders)));
    }

    public function test_every_core_category_is_translated_in_each_locale(): void
    {
        foreach (['es', 'en'] as $locale) {
            foreach (CoreKnowledgeCategories::all() as $category) {
                $this->assertTrue(
                    trans()->hasForLocale($category->labelKey, $locale),
                    "Missing {$locale} translation for {$category->labelKey}",
                );
            }
        }

        $this->assertSame('Asociación', trans('knowledge.categories.association', [], 'es'));
    }

    /**
     * @return array<string, KnowledgeCategory>
     */
    private function byId(): array
    {
        $categories = [];
        foreach (CoreKnowledgeCategories::all() as $category) {
            $categories[$category->id] = $category;
        }

        return $categories;
    }
}
