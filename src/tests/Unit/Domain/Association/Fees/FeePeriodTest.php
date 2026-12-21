<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Association\Fees;

use App\Domain\Association\Fees\FeePeriod;
use Tests\TestCase;

final class FeePeriodTest extends TestCase
{
    public function test_every_period_has_a_label_in_spanish(): void
    {
        $this->app->setLocale('es');

        $this->assertSame(
            ['Año natural', 'Curso académico', 'Doce meses desde el alta', 'Mensual', 'Pago único'],
            array_map(static fn (FeePeriod $period): string => $period->label(), FeePeriod::cases()),
        );
    }

    public function test_every_period_has_a_label_in_english(): void
    {
        $this->app->setLocale('en');

        foreach (FeePeriod::cases() as $period) {
            $this->assertStringNotContainsString('association.', $period->label());
        }
    }
}
