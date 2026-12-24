<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Legal\Reserves\EventRegistrationsReserve;
use Tests\Support\Legal\PrivacyPolicyPiecesContractTests;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\TestCase;

/**
 * A module with sources on two bases: the registrations (a contract, explained by the shared block of the
 * core) and the address that notifies the organizer (a legitimate interest, a use of its own) (core#1278).
 */
final class PrivacyPolicyPiecesEventRegistrationsTest extends TestCase
{
    use PrivacyPolicyPiecesContractTests;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(PrivacyPolicyPiecesRegistryInterface::class)->register(EventRegistrationsReserve::class, 'event-registrations');
        $this->app->bind('event-registrations.registrations-source', static fn (): FakePersonalDataSource => new FakePersonalDataSource(
            'event-registrations.registrations',
            describe: static fn (): array => [new PersonalDataCategoryDTO('Inscripciones', 'Gestionar la plaza', PersonalDataLegalBasis::Contract)],
        ));
        $this->app->bind('event-registrations.notification-addresses-source', static fn (): FakePersonalDataSource => new FakePersonalDataSource(
            'event-registrations.notification-addresses',
            describe: static fn (): array => [new PersonalDataCategoryDTO('Correo de avisos', 'Avisar a quien organiza', PersonalDataLegalBasis::LegitimateInterests)],
        ));
        $sources = $this->app->make(PersonalDataSourceRegistryInterface::class);
        $sources->register('event-registrations.registrations-source', 'event-registrations');
        $sources->register('event-registrations.notification-addresses-source', 'event-registrations');
    }

    protected function privacyPolicyPiecesOwner(): string
    {
        return 'event-registrations';
    }
}
