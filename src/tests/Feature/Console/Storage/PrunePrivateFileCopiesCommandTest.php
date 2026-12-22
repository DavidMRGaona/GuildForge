<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Storage;

use App\Infrastructure\PrivateFiles\PrivateUploadCopies;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;
use Tests\Support\PrivateFiles\PrivateCopiesFolder;
use Tests\TestCase;

final class PrunePrivateFileCopiesCommandTest extends TestCase
{
    use PrivateCopiesFolder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(PrivateUploadCopies::class, new PrivateUploadCopies($this->privateCopiesFolder()));
    }

    protected function tearDown(): void
    {
        $this->removePrivateCopiesFolder();

        parent::tearDown();
    }

    public function test_it_deletes_the_copies_left_for_more_than_an_hour(): void
    {
        $this->leftCopy('private-upload-old111', minutesAgo: 61);
        $this->leftCopy('private-upload-new222', minutesAgo: 59);

        $this->artisanCommand('private-files:prune-copies')
            ->expectsOutputToContain('Deleted 1 leftover copies')
            ->assertSuccessful();

        $this->assertSame(['private-upload-new222'], $this->leftInPrivateCopiesFolder());
    }

    public function test_a_folder_that_cannot_be_listed_fails_and_is_logged(): void
    {
        $this->app->instance(PrivateUploadCopies::class, new PrivateUploadCopies($this->privateCopiesFolder().'/missing'));
        $log = Log::spy();

        $this->artisanCommand('private-files:prune-copies')->assertFailed();

        $log->shouldHaveReceived('error')->once();
    }

    public function test_it_runs_every_hour_without_overlapping(): void
    {
        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'private-files:prune-copies'),
        ));

        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events[0]->expression);
        $this->assertTrue($events[0]->withoutOverlapping);
        // A run that dies midway must not keep the next ones waiting
        $this->assertSame(55, $events[0]->expiresAt);
    }

    private function leftCopy(string $name, int $minutesAgo): void
    {
        $path = $this->privateCopiesFolder().'/'.$name;
        file_put_contents($path, 'a private document');
        touch($path, time() - $minutesAgo * 60);
    }
}
