<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Listeners;

use App\Application\Mail\Services\MailConfigurationServiceInterface;
use Illuminate\Mail\Events\MessageSending;

/**
 * «Envío de correos activado» of the mail settings, turned off, stops every mail (core#1131).
 */
final readonly class StopMailWhenTurnedOff
{
    public function __construct(
        private MailConfigurationServiceInterface $mail,
    ) {}

    /**
     * Laravel stops asking at the first listener that answers: nothing when mail may go on, so that the
     * sending limit is asked next.
     */
    public function handle(MessageSending $event): ?false
    {
        return $this->mail->isMailEnabled() ? null : false;
    }
}
