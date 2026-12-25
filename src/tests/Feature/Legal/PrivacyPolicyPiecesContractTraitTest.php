<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Legal\Reserves\GameTablesReserve;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Legal\EmptyPieces;
use Tests\Support\Legal\PrivacyPolicyPiecesContractTests;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\TestCase;

/**
 * The checks a module runs on its pieces, run here on a module written against the contract (core#1278),
 * and what they say when something is wrong.
 */
final class PrivacyPolicyPiecesContractTraitTest extends TestCase
{
    use PrivacyPolicyPiecesContractTests;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(PrivacyPolicyPiecesRegistryInterface::class)->register(GameTablesReserve::class, 'game-tables');
        // Its personal data source declares what its uses rely on
        $this->app->bind('game-tables.fake-source', static fn (): FakePersonalDataSource => new FakePersonalDataSource(
            'game-tables.participants',
            describe: static fn (): array => [
                new PersonalDataCategoryDTO('Inscripciones', 'Gestionar la plaza', PersonalDataLegalBasis::Contract),
                new PersonalDataCategoryDTO('Huella', 'Evitar repetidas', PersonalDataLegalBasis::LegitimateInterests),
            ],
        ));
        $this->app->make(PersonalDataSourceRegistryInterface::class)->register('game-tables.fake-source', 'game-tables');
    }

    protected function privacyPolicyPiecesOwner(): string
    {
        return 'game-tables';
    }

    #[Test]
    public function a_basis_a_source_declares_and_no_use_explains_is_named_with_where_it_comes_from(): void
    {
        $this->app->bind('game-tables.consent-source', static fn (): FakePersonalDataSource => new FakePersonalDataSource(
            'game-tables.photos',
            describe: static fn (): array => [new PersonalDataCategoryDTO('Fotos', 'Mostrarlas', PersonalDataLegalBasis::Consent)],
        ));
        $this->app->make(PersonalDataSourceRegistryInterface::class)->register('game-tables.consent-source', 'game-tables');

        try {
            $this->test_policy_pieces_explain_the_legal_bases_of_the_personal_data_sources();
            $this->fail('A basis nobody explains was accepted.');
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('game-tables.photos ("Fotos")', $failure->getMessage());
            $this->assertStringContainsString('consent', $failure->getMessage());
            $this->assertStringContainsString('legalBases', $failure->getMessage());
        }
    }

    #[Test]
    public function a_basis_a_use_relies_on_and_no_source_declares_is_named_too(): void
    {
        $this->app->bind('game-tables.fake-source', static fn (): FakePersonalDataSource => new FakePersonalDataSource(
            'game-tables.participants',
            describe: static fn (): array => [new PersonalDataCategoryDTO('Inscripciones', 'Gestionar la plaza', PersonalDataLegalBasis::Contract)],
        ));

        try {
            $this->test_policy_pieces_explain_the_legal_bases_of_the_personal_data_sources();
            $this->fail('A basis nobody declares was accepted.');
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('game-tables.history', $failure->getMessage());
            $this->assertStringContainsString('legitimate_interests', $failure->getMessage());
        }
    }

    #[Test]
    public function a_period_written_in_a_text_is_checked_against_the_constant(): void
    {
        $this->assertPolicyPiecesStatePeriod(180, 'días');
        $this->assertPolicyPiecesStatePeriod(12, 'meses');
        $this->assertPolicyPiecesStatePeriod(14, 'días');

        try {
            $this->assertPolicyPiecesStatePeriod(90, 'días');
            $this->fail('A period no text states was accepted.');
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('90 días', $failure->getMessage());
        }

        // Part of another number is not the period
        try {
            $this->assertPolicyPiecesStatePeriod(80, 'días');
            $this->fail('The period was found inside another number.');
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('The code uses 80 días', $failure->getMessage());
        }
    }

    #[Test]
    public function a_module_that_keeps_nothing_and_has_sources_is_told_which_one_to_take_away(): void
    {
        $this->app->make(PrivacyPolicyPiecesRegistryInterface::class)->markUnreadable('game-tables', 'sources_contradiction');

        try {
            $this->policyPieces();
            $this->fail('A module that contradicts itself was accepted.');
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('registerPersonalDataSources()', $failure->getMessage());
            $this->assertStringContainsString('keepsNoPersonalData()', $failure->getMessage());
        }
    }

    #[Test]
    public function a_module_that_registers_nothing_is_told_so(): void
    {
        $this->app->make(PrivacyPolicyPiecesRegistryInterface::class)->unregisterModule('game-tables');

        try {
            $this->policyPieces();
            $this->fail('A module without pieces was accepted.');
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('registerPrivacyPolicyPieces', $failure->getMessage());
        }
    }

    #[Test]
    public function a_class_that_says_nothing_is_told_with_what_to_do_instead(): void
    {
        $this->app->make(PrivacyPolicyPiecesRegistryInterface::class)->register(EmptyPieces::class, 'game-tables');

        try {
            $this->policyPieces();
            $this->fail('A class that says nothing was accepted.');
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('keepsNoPersonalData()', $failure->getMessage());
            $this->assertStringContainsString(EmptyPieces::class, $failure->getMessage());
        }
    }
}
