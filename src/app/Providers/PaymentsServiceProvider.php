<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Payments\Services\PaymentPublisherInterface;
use App\Application\Payments\Services\PaymentReaderInterface;
use App\Application\Payments\Services\PaymentSourceRegistryInterface;
use App\Infrastructure\Payments\EventPaymentPublisher;
use App\Infrastructure\Payments\PaymentReader;
use App\Infrastructure\Payments\PaymentSourceRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * The payment sources contract (core#1024): modules offer the payments they received, consumers read
 * them. The registry is a singleton the modules fill while they boot; the reader is scoped, so the
 * sources it builds and the warnings it remembers in memory last one request or job (the cache keeps
 * warnings apart for a day). The core offers no payments of its own.
 */
final class PaymentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Built by hand so the cache is only asked for when warning, not at boot
        $this->app->singleton(PaymentSourceRegistryInterface::class, static fn ($app): PaymentSourceRegistry => new PaymentSourceRegistry($app));
        $this->app->scoped(PaymentReaderInterface::class, PaymentReader::class);
        // Scoped: what an open transaction is about to announce is known to every caller of the request or job
        $this->app->scoped(PaymentPublisherInterface::class, EventPaymentPublisher::class);
    }
}
