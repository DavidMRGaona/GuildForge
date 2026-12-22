<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Failures;

use Illuminate\Mail\Mailer;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Laravel tells when a mail is sent, never when it could not be: this mailer does (core#1130), and lets
 * the failure go on as before.
 */
final class FailureNotingMailer extends Mailer
{
    private ?FailedMails $failures = null;

    public function notingFailuresIn(FailedMails $failures): self
    {
        $this->failures = $failures;

        return $this;
    }

    /**
     * @return SentMessage|null
     */
    protected function sendSymfonyMessage(Email $message)
    {
        $this->failures?->leaving($message, $this->name);

        try {
            return parent::sendSymfonyMessage($message);
        } catch (Throwable $exception) {
            $this->failures?->failed($exception);

            throw $exception;
        } finally {
            $this->failures?->left();
        }
    }
}
