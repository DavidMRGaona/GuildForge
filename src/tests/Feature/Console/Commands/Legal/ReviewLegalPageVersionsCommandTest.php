<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands\Legal;

use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

final class ReviewLegalPageVersionsCommandTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_it_keeps_the_text_of_each_page_with_a_text_and_then_only_what_changes_by_itself(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_entity_name', 'Primera');
        $settings->set('legal_notice_content', '<p>{{nombre}}</p>');
        $settings->set('legal_notice_published', '1');

        $this->review(1);
        $this->review(0);

        $settings->set('legal_entity_name', 'Segunda');
        $this->review(1);

        $rows = LegalPageVersionModel::query()->where('page', 'aviso-legal')->orderBy('created_at')->orderBy('id')->get();
        $this->assertSame(['before_history', 'reviewed'], $rows->pluck('reason')->all());
        $this->assertSame([null, null], $rows->pluck('changed_by')->all());
        $this->assertTrue($rows->first()?->published);
    }

    public function test_it_is_scheduled_daily(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())->filter(static fn ($event): bool => str_contains((string) $event->command, 'legal-pages:review-versions'));

        $this->assertCount(1, $events);
        $this->assertSame('0 0 * * *', $events->first()?->expression);
    }

    private function review(int $written): void
    {
        $command = $this->artisan('legal-pages:review-versions');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutput('Versions written: '.$written)->assertSuccessful();
    }
}
