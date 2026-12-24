<?php

declare(strict_types=1);

namespace App\Infrastructure\AccountDeletion;

/** How somebody in the administration is told of deactivated accounts about to be anonymized (core#1265) */
enum NoticeWay
{
    case Mail;

    /** They chose not to get these by mail: the bell is where they look, paused or not */
    case Bell;

    /** By mail once their pause ends. Until then nothing tells them: a pause is no choice of the bell */
    case Paused;

    /** They turned them off by mail and in the bell */
    case Nowhere;

    /** What they chose cannot be read, so nothing would show that they were told */
    case Unknown;
}
