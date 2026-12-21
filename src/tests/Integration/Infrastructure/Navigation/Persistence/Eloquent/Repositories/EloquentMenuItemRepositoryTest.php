<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Navigation\Persistence\Eloquent\Repositories;

use App\Infrastructure\Navigation\Persistence\Eloquent\Models\MenuItemModel;
use App\Infrastructure\Navigation\Persistence\Eloquent\Repositories\EloquentMenuItemRepository;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

final class EloquentMenuItemRepositoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private EloquentMenuItemRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = new EloquentMenuItemRepository;
    }

    public function test_deactivate_by_module(): void
    {
        MenuItemModel::factory()->create([
            'module' => 'blog',
            'is_active' => true,
            'label' => 'Blog Item 1',
        ]);

        MenuItemModel::factory()->create([
            'module' => 'blog',
            'is_active' => true,
            'label' => 'Blog Item 2',
        ]);

        MenuItemModel::factory()->create([
            'module' => 'events',
            'is_active' => true,
            'label' => 'Events Item',
        ]);

        $this->repository->deactivateByModule('blog');

        $this->assertDatabaseHas('menu_items', [
            'label' => 'Blog Item 1',
            'is_active' => false,
        ]);

        $this->assertDatabaseHas('menu_items', [
            'label' => 'Blog Item 2',
            'is_active' => false,
        ]);

        $this->assertDatabaseHas('menu_items', [
            'label' => 'Events Item',
            'is_active' => true,
        ]);
    }

    public function test_activate_by_module_brings_back_only_the_links_the_module_switched_off(): void
    {
        MenuItemModel::factory()->create([
            'module' => 'blog',
            'is_active' => true,
            'label' => 'Blog Item 1',
        ]);

        MenuItemModel::factory()->create([
            'module' => 'blog',
            'is_active' => false,
            'label' => 'Blog Item switched off by hand',
        ]);

        MenuItemModel::factory()->create([
            'module' => 'events',
            'is_active' => false,
            'label' => 'Events Item',
        ]);

        $this->repository->deactivateByModule('blog');
        $this->repository->activateByModule('blog');

        $this->assertDatabaseHas('menu_items', [
            'label' => 'Blog Item 1',
            'is_active' => true,
            'deactivated_with_module' => false,
        ]);

        $this->assertDatabaseHas('menu_items', [
            'label' => 'Blog Item switched off by hand',
            'is_active' => false,
            'deactivated_with_module' => false,
        ]);

        $this->assertDatabaseHas('menu_items', [
            'label' => 'Events Item',
            'is_active' => false,
        ]);
    }

    public function test_deactivate_by_module_marks_only_the_links_that_were_active(): void
    {
        MenuItemModel::factory()->create([
            'module' => 'blog',
            'is_active' => true,
            'label' => 'Active',
        ]);

        MenuItemModel::factory()->create([
            'module' => 'blog',
            'is_active' => false,
            'label' => 'Switched off by hand',
        ]);

        $this->repository->deactivateByModule('blog');

        $this->assertDatabaseHas('menu_items', [
            'label' => 'Active',
            'is_active' => false,
            'deactivated_with_module' => true,
        ]);

        $this->assertDatabaseHas('menu_items', [
            'label' => 'Switched off by hand',
            'is_active' => false,
            'deactivated_with_module' => false,
        ]);
    }

    public function test_deactivating_twice_still_brings_back_what_the_first_time_switched_off(): void
    {
        MenuItemModel::factory()->create([
            'module' => 'blog',
            'is_active' => true,
            'label' => 'Active',
        ]);

        $this->repository->deactivateByModule('blog');
        $this->repository->deactivateByModule('blog');
        $this->repository->activateByModule('blog');

        $this->assertDatabaseHas('menu_items', [
            'label' => 'Active',
            'is_active' => true,
        ]);
    }

    public function test_activate_by_module_leaves_alone_links_without_the_mark(): void
    {
        MenuItemModel::factory()->create([
            'module' => 'blog',
            'is_active' => false,
            'label' => 'Seeded inactive',
        ]);

        $this->repository->activateByModule('blog');

        $this->assertDatabaseHas('menu_items', [
            'label' => 'Seeded inactive',
            'is_active' => false,
        ]);
    }

    public function test_switching_a_link_off_by_hand_while_its_module_is_disabled_keeps_it_off(): void
    {
        $item = MenuItemModel::factory()->create([
            'module' => 'blog',
            'is_active' => true,
        ]);

        $this->repository->deactivateByModule('blog');

        $item->refresh();
        $item->update(['is_active' => true]);
        $item->update(['is_active' => false]);

        $this->repository->activateByModule('blog');

        $item->refresh();
        $this->assertFalse($item->is_active);
        $this->assertFalse($item->deactivated_with_module);
    }

    public function test_switching_a_link_on_by_hand_while_its_module_is_disabled_drops_the_mark(): void
    {
        $item = MenuItemModel::factory()->create([
            'module' => 'blog',
            'is_active' => true,
        ]);

        $this->repository->deactivateByModule('blog');

        $item->refresh();
        $item->update(['is_active' => true]);

        $item->refresh();
        $this->assertTrue($item->is_active);
        $this->assertFalse($item->deactivated_with_module);
    }

    public function test_saving_a_link_without_switching_it_keeps_the_mark(): void
    {
        $item = MenuItemModel::factory()->create([
            'module' => 'blog',
            'is_active' => true,
            'label' => 'Before',
        ]);

        $this->repository->deactivateByModule('blog');

        $item->refresh();
        $item->update(['label' => 'After']);

        $this->repository->activateByModule('blog');

        $this->assertTrue($item->refresh()->is_active);
    }

    public function test_delete_by_module(): void
    {
        MenuItemModel::factory()->create([
            'module' => 'blog',
            'label' => 'Blog Item 1',
        ]);

        MenuItemModel::factory()->create([
            'module' => 'blog',
            'label' => 'Blog Item 2',
        ]);

        MenuItemModel::factory()->create([
            'module' => 'events',
            'label' => 'Events Item',
        ]);

        $this->repository->deleteByModule('blog');

        $this->assertDatabaseMissing('menu_items', [
            'label' => 'Blog Item 1',
        ]);

        $this->assertDatabaseMissing('menu_items', [
            'label' => 'Blog Item 2',
        ]);

        $this->assertDatabaseHas('menu_items', [
            'label' => 'Events Item',
        ]);

        $this->assertCount(1, MenuItemModel::all());
    }
}
