<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;

/**
 * Notes whatever leaves the database while it watches (core#1057): files written or deleted on any
 * disk, jobs queued or run, mails, notifications and HTTP requests. What waits for a commit that never
 * comes is not noted, since it never happens. The disks stay replaced until the end of the test.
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
        Event::listen(NotificationSending::class, function (NotificationSending $event): void {
            $this->note('notification: '.$event->notification::class);
        });
        Event::listen(MessageSending::class, function (): void {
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
