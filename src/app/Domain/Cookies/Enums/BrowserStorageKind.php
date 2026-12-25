<?php

declare(strict_types=1);

namespace App\Domain\Cookies\Enums;

/**
 * Where the browser keeps it, which says how long it stays.
 */
enum BrowserStorageKind: string
{
    /** `localStorage`: until the person clears the browser's data */
    case Local = 'local';

    /** `sessionStorage`: until the tab is closed */
    case Session = 'session';
}
