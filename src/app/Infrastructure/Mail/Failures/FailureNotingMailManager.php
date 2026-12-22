<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Failures;

use Illuminate\Mail\Mailer;
use Illuminate\Mail\MailManager;

/**
 * Laravel's mail manager, building mailers that note the mails they could not send (core#1130). Not final:
 * `Mail::shouldReceive()`, in the tests of the core and of the modules, makes a double of it.
 */
class FailureNotingMailManager extends MailManager
{
    /**
     * As the parent's, with another class.
     *
     * @param  array<string, mixed>  $config
     */
    public function build($config): Mailer
    {
        $name = $config['name'] ?? null;
        $mailer = new FailureNotingMailer(
            is_string($name) ? $name : 'ondemand',
            $this->app->make('view'),
            $this->createSymfonyTransport($config),
            $this->app->make('events'),
        );

        if ($this->app->bound('queue')) {
            $mailer->setQueue($this->app->make('queue'));
        }

        return $mailer->notingFailuresIn($this->app->make(FailedMails::class));
    }
}
