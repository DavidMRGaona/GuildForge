<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Filament\Pages\Settings\LegalPagesSettings;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

final class LegalPagesHistoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = UserModel::factory()->admin()->create();
        $this->actingAs($this->admin);
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }

    public function test_saving_a_new_text_keeps_a_version_with_the_account_that_saved_it(): void
    {
        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_notice_published' => true, 'legal_notice_content' => '<p>Aviso nuevo</p>'])
            ->call('save')
            ->assertHasNoFormErrors();

        $versions = $this->app->make(LegalPageVersionsInterface::class)->forPage('aviso-legal');

        $this->assertCount(1, $versions);
        $this->assertSame('<p>Aviso nuevo</p>', $versions[0]->content);
        $this->assertSame((string) $this->admin->id, $versions[0]->changedBy);
    }

    public function test_the_text_there_was_before_the_history_is_kept_the_first_time_it_changes(): void
    {
        $this->settings()->set('legal_cookies_content', '<p>Texto antiguo</p>');

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_cookies_content' => '<p>Texto nuevo</p>'])
            ->call('save');

        $contents = array_map(static fn ($v): string => $v->content, array_reverse($this->app->make(LegalPageVersionsInterface::class)->forPage('politica-de-cookies')));

        $this->assertSame(['<p>Texto antiguo</p>', '<p>Texto nuevo</p>'], $contents);
    }

    public function test_saving_the_page_without_touching_a_text_keeps_no_version_of_it(): void
    {
        $this->settings()->set('legal_terms_content', '<p>Igual</p>');

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_entity_name' => 'Asociación Dados'])
            ->call('save');

        $this->assertSame(0, LegalPageVersionModel::query()->where('page', 'terminos-y-condiciones')->count());
    }

    public function test_the_text_is_not_saved_when_its_version_cannot_be_written(): void
    {
        $this->settings()->set('legal_notice_content', '<p>Antes</p>');
        $versions = Mockery::mock(LegalPageVersionsInterface::class);
        $versions->shouldReceive('recordChange')->andThrow(LegalHistoryNotWritableException::unavailable());
        $this->app->instance(LegalPageVersionsInterface::class, $versions);

        Livewire::test(LegalPagesSettings::class)
            ->fillForm(['legal_notice_content' => '<p>Despues</p>', 'legal_entity_name' => 'Cambiado'])
            ->call('save')
            ->assertNotified(__('filament.pages.legal.history.not_saved_title'));

        $this->assertSame('<p>Antes</p>', $this->settings()->get('legal_notice_content'));
        $this->assertNotSame('Cambiado', $this->settings()->get('legal_entity_name'));
    }
}
