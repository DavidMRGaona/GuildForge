<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;

final class SendsAfterDeletingItself implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        $this->delete();
        Mail::raw('Text', static fn (Message $message): Message => $message->to('ana@example.com')->subject('Subject'));
    }
}
