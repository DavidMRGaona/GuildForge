<?php

declare(strict_types=1);

namespace App\Domain\Mail\Enums;

enum EmailStatus: string
{
    case Sent = 'sent';
    case Failed = 'failed';
    case Bounced = 'bounced';
    case Complained = 'complained';

    /**
     * The mails the provider took to deliver, whatever it told about them later: they all count
     * towards its limits (core#1120).
     *
     * @return list<self>
     */
    public static function takenByProvider(): array
    {
        return [self::Sent, self::Bounced, self::Complained];
    }

    public function label(): string
    {
        return match ($this) {
            self::Sent => 'Enviado',
            self::Failed => 'Fallido',
            self::Bounced => 'Rebotado',
            self::Complained => 'Queja',
        };
    }
}
