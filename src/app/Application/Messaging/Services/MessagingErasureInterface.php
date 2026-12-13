<?php

declare(strict_types=1);

namespace App\Application\Messaging\Services;

/**
 * What anonymizing an account takes from private messaging, called inside the anonymization's
 * transaction: it leaves every free conversation (one left empty is deleted), every message it
 * wrote loses its text, conversations of modules where it was the other side are deleted, and its
 * reads and starts go. Safe to repeat.
 */
interface MessagingErasureInterface
{
    public function forget(string $userId): void;
}
