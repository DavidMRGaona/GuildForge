<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Enums;

/**
 * Why a reader reports a private message (core#906).
 */
enum ReportReason: string
{
    case Spam = 'spam';
    case Offensive = 'offensive';
    case Harassment = 'harassment';
    case PersonalData = 'personal_data';
    case Other = 'other';
}
