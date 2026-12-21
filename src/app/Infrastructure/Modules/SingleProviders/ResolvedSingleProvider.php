<?php

declare(strict_types=1);

namespace App\Infrastructure\Modules\SingleProviders;

/**
 * The one provider of a contract, built for this call, with where it came from.
 *
 * @template T of object
 */
final readonly class ResolvedSingleProvider
{
    /**
     * @param  T  $instance
     */
    public function __construct(
        public object $instance,
        public string $class,
        public string $module,
    ) {}
}
