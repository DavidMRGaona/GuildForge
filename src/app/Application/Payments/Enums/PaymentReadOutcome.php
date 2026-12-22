<?php

declare(strict_types=1);

namespace App\Application\Payments\Enums;

/**
 * How reading a payment source went (core#1024). Only `Read` is an answer: `Missing` (no module
 * registers the type: it is disabled or gone) and `Failed` (registered, but it cannot be built now,
 * shares its type with another, threw or broke the contract; warned once a day) both mean «unknown»,
 * so a consumer changes nothing of what it keeps.
 */
enum PaymentReadOutcome: string
{
    case Read = 'read';
    case Missing = 'missing';
    case Failed = 'failed';
}
