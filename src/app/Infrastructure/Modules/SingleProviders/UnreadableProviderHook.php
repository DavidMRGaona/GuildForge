<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\SingleProviders;

use LogicException;

/**
 * Stands for the provider of a module whose hook threw (core#1017): the module may offer the
 * contract, so it is registered as offered (SingleProvider::isOffered() is true) and cannot be
 * built (resolve() warns `unbuildable` and gives null), and its reader fails closed instead of
 * taking the site for one without the module. Never built for anything else.
 */
final class UnreadableProviderHook
{
    public function __construct()
    {
        throw new LogicException('The module hook that names this provider threw, so the provider cannot be built.');
    }
}
