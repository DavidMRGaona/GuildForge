<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\TagResource\Pages\CreateTag;
use App\Infrastructure\Persistence\Eloquent\Models\TagModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The colour of a tag is painted on the site as it was written, in a column of 7 characters (core#1119).
 */
final class TagColourTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_colour_that_is_none_is_refused_with_the_reason(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(CreateTag::class)
            ->fillForm(['name' => 'Rol', 'slug' => 'rol', 'color' => 'cornflowerblue'])
            ->call('create')
            ->assertHasFormErrors(['color'])
            ->assertSee(__('validation.hex_colour'));

        $this->assertSame(0, TagModel::query()->count());
    }

    public function test_a_tag_needs_a_colour(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(CreateTag::class)
            ->fillForm(['name' => 'Rol', 'slug' => 'rol', 'color' => null])
            ->call('create')
            ->assertHasFormErrors(['color' => 'required']);
    }

    public function test_a_short_colour_is_saved_whole(): void
    {
        $this->actingAs(UserModel::factory()->admin()->create());

        Livewire::test(CreateTag::class)
            ->fillForm(['name' => 'Rol', 'slug' => 'rol', 'color' => '#f60'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('#FF6600', TagModel::query()->sole()->color);
    }
}
