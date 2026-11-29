<?php

declare(strict_types=1);

namespace App\Domain\Mail\Enums;

/**
 * The «Cifrado» choice of the SMTP settings. «SSL» is TLS from the first byte (`smtps`); «TLS» is
 * STARTTLS and refuses a server that does not offer it; «Ninguno» does not require it, though the
 * connection still upgrades when the server offers it. Port 465 only speaks TLS from the first
 * byte, whatever was chosen.
 */
enum SmtpEncryption: string
{
    case Tls = 'tls';
    case Ssl = 'ssl';
    case None = '';

    public const int IMPLICIT_TLS_PORT = 465;

    /** The stored value read without case or spaces; anything unknown requires encryption. */
    public static function fromStored(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::Tls;
    }

    /** `smtps` (TLS from the first byte) or `smtp`, as Laravel's `scheme` key expects it. */
    public function scheme(int $port): string
    {
        return $this === self::Ssl || $port === self::IMPLICIT_TLS_PORT ? 'smtps' : 'smtp';
    }

    /** Whether the connection must be upgraded with STARTTLS or not be used at all. */
    public function requiresStartTls(int $port): bool
    {
        return $this === self::Tls && $this->scheme($port) === 'smtp';
    }

    /** Key under `filament.mail.encryption_options` */
    public function translationKey(): string
    {
        return match ($this) {
            self::Tls => 'tls',
            self::Ssl => 'ssl',
            self::None => 'none',
        };
    }
}
