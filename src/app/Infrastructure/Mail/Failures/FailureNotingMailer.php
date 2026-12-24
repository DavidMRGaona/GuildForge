<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Failures;

use App\Infrastructure\Support\ExceptionMessage;
use Closure;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\SentMessage as LaravelSentMessage;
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
     * A mail that fails is told without addresses (core#1291): the service repeats the recipient's in its
     * answer, and an address that is not valid is named in the error.
     *
     * @param  Mailable|string|array<mixed>  $view
     * @param  array<mixed>  $data
     * @param  Closure|string|null  $callback
     * @return LaravelSentMessage|null
     */
    public function send($view, array $data = [], $callback = null)
    {
        try {
            return parent::send($view, $data, $callback);
        } catch (Throwable $exception) {
            ExceptionMessage::rewriteAll($exception, FailureReason::withoutAddresses(...));

            throw $exception;
        }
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
