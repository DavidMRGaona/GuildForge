<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;

/**
 * Notes whatever leaves the database while it watches (core#1057): files written or deleted on any
 * disk, jobs queued or run, mails, notifications and HTTP requests. What waits for a commit that never
 * comes is not noted, since it never happens. The disks stay replaced until the end of the test.
 *
 * It does not see cache writes nor clients that do not go through Laravel's (Guzzle used directly, a
 * provider's SDK), and a test that fakes the queue, mail, notifications or events hides them from it.
 */
final class OutsideEffects
{
    private readonly RecordingDiskAdapter $disks;

    /** @var list<string> */
    private array $events = [];

    public function __construct(private readonly Application $app)
    {
        $this->disks = new RecordingDiskAdapter;
    }

    public function watch(): void
    {
        /** @var array<string, array<string, mixed>> $disks */
        $disks = $this->app->make('config')->get('filesystems.disks', []);

        foreach ($disks as $name => $config) {
            Storage::set($name, new FilesystemAdapter(new Filesystem($this->disks), $this->disks, $config));
        }

        Event::listen(JobQueued::class, fn (JobQueued $event) => $this->note('job queued: '.(is_object($event->job) ? $event->job::class : 'raw')));
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => $this->note('job run: '.$event->job->resolveName()));
        // Once sent, never `NotificationSending` or `MessageSending`: Laravel stops at the first
        // listener of those that answers, and the core's own (preferences, quota) come before this one
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            $this->note('notification: '.$event->notification::class);
        });
        Event::listen(MessageSent::class, function (): void {
            $this->note('mail');
        });
        Event::listen(RequestSending::class, function (): void {
            $this->note('http request');
        });
    }

    /**
     * @return list<string>
     */
    public function found(): array
    {
        return [...$this->events, ...$this->disks->changes];
    }

    private function note(string $effect): void
    {
        $this->events[] = $effect;
    }
}
