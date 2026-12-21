<?php

declare(strict_types=1);

namespace App\Domain\Payments;

/**
 * How a payment was made (core#1024). A closed list: whoever offers payments maps its own methods to
 * these, and anything that fits none of them is `Other`.
 */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case BankTransfer = 'bank_transfer';
    case Card = 'card';
    case Other = 'other';
}
