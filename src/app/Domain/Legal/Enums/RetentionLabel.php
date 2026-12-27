<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * The labels of the privacy policy that follow the retention periods set on «Privacidad»
 * (core#1061). A legal text holds the token; the public page replaces it when it is shown, so
 * the text never carries a number that the administration may change later.
 */
enum RetentionLabel: string
{
    /** A whole clause: how long a former member's record is kept and what happens then (changes when the period is off) */
    case FormerMembers = 'plazo_socios';

    /** The grace period of a self-service deletion, as an amount («14 días») */
    case DeletionGrace = 'plazo_baja';

    /** A whole clause: what happens to an account without activity (changes when the period is off) */
    case AccountInactivity = 'plazo_inactividad';

    /** A whole clause: what happens to the personal data of guests (changes when the period is off) */
    case GuestAnonymization = 'plazo_invitados';

    /** How long the log of mails sent to people is kept, as an amount («90 días») */
    case EmailLog = 'plazo_correos';

    /** How long the record of a cookie choice is kept once the choice expired, as an amount («3 años») */
    case CookieConsentLog = 'plazo_cookies';

    /** How long the contact people of an archived organization are kept, as an amount («2 años») */
    case ArchivedContacts = 'plazo_contactos';

    /** How long it is kept that the administration answered somebody about their personal data, as an amount («3 años») */
    case DataRequests = 'plazo_peticiones';

    /** A whole clause: how long the records of what the administration does are kept (changes when the period is off) */
    case InternalLogs = 'plazo_registros';

    /** A whole clause: how long the books keep names and vouchers, and what waits longer (changes when the period is off) */
    case AccountingRecords = 'plazo_contabilidad';

    /** How long a rejected proposal is kept before it is deleted, as an amount («90 días»), from the proposals setting (core#1306) */
    case RejectedProposals = 'plazo_propuestas';

    public function token(): string
    {
        return '{{'.$this->value.'}}';
    }

    public function isClause(): bool
    {
        return in_array($this, [self::AccountInactivity, self::GuestAnonymization, self::FormerMembers, self::InternalLogs, self::AccountingRecords], true);
    }

    /**
     * Every label in a text, as written: `{{plazo_socios}}`, but also `{{ plazo_socios }}` or
     * `{{Plazo_Socios}}` (people type spaces and capitals), and with the editor's own tags or
     * non-breaking spaces around the name inside the braces. A name split by a tag in the middle
     * is not a label. The first group is the name.
     */
    public const string PATTERN = '/\{\{(?:\s|&nbsp;|<[^>]*>)*(plazo_[a-z_]+)(?:\s|&nbsp;|<[^>]*>)*\}\}/i';

    public static function fromName(string $name): ?self
    {
        return self::tryFrom(strtolower($name));
    }

    /**
     * @return list<string>
     */
    public static function tokens(): array
    {
        return array_map(static fn (self $label): string => $label->token(), self::cases());
    }
}
