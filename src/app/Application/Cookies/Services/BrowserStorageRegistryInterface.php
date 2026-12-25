<?php

declare(strict_types=1);

namespace App\Application\Cookies\Services;

use App\Application\Cookies\DTOs\DeclaredBrowserStorageDTO;

/**
 * Where modules declare what they keep in the visitor's browser without being a cookie (core#1307):
 * `localStorage` and `sessionStorage`. The cookie policy lists it next to the cookies.
 */
interface BrowserStorageRegistryInterface
{
    /**
     * @param  string  $module  the module that keeps it, by its name («forum»)
     */
    public function declare(string $module, DeclaredBrowserStorageDTO $storage): void;

    /**
     * @return list<DeclaredBrowserStorageDTO> in declaration order, the same name once
     */
    public function of(string $module): array;
}
