<?php

declare(strict_types=1);

namespace App\Application\Payments\DTOs;

use App\Application\Payments\PaymentText;
use App\Application\Support\OneLineText;
use App\Domain\Activity\ActivityIdentifierRule;

/**
 * How a payment is shown to the person viewing (core#1024): the payer's name and, optionally, a link to
 * the panel when they may see it; otherwise a neutral title («Cuota de socio») and no link. Never an
 * email, a phone or an address: a description holding an email is dropped by the core.
 *
 * Which name (core#1341): the account name (`users.name`), or the one in the source's own records, only
 * for whoever may already read it in the panel. Anybody else the source lets know who paid gets the
 * public name (`display_name`), and the neutral title when there is none: never the account name instead.
 */
final readonly class PaymentDescriptionDTO
{
    public const int TITLE_MAX_LENGTH = 200;

    /** Kept in lower case when it is a UUID */
    public string $paymentId;

    /** One line of plain text, cut to TITLE_MAX_LENGTH */
    public string $title;

    /**
     * @param  string|null  $url  a path of the site or an https address; the core drops any other link and keeps the title
     */
    public function __construct(
        string $paymentId,
        string $title,
        public ?string $url = null,
    ) {
        $this->paymentId = ActivityIdentifierRule::stableId($paymentId) ?? $paymentId;
        $this->title = OneLineText::of($title, self::TITLE_MAX_LENGTH);
    }

    /** What the contract refuses in it (`id`, `title` or `contact`), or null when it is valid */
    public function invalidReason(): ?string
    {
        return match (true) {
            ! ActivityIdentifierRule::isStableId($this->paymentId) => 'id',
            $this->title === '' => 'title',
            PaymentText::holdsEmail($this->title) => 'contact',
            default => null,
        };
    }
}
