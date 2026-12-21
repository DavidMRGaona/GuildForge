<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

/**
 * The common checks run against a source that keeps guests (core#1055), as most modules do and no
 * core source does, and refuse a seed that would hide a source comparing addresses with case.
 */
final class GuestPersonalDataSourceContractTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    private bool $normalises = false;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('personal_data_guests', static function (Blueprint $table): void {
            $table->id();
            $table->string('user_id')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
        });

        $this->app->bind('guests-personal-data-source', fn (): PersonalDataSourceInterface => $this->personalDataSource());
        $this->app->make(PersonalDataSourceRegistryInterface::class)->register('guests-personal-data-source', 'guests');
    }

    public function test_a_seed_with_the_normalised_address_is_refused(): void
    {
        $person = PersonalDataPerson::make();
        DB::table('personal_data_guests')->insert(['name' => $person->name(), 'email' => $person->normalisedEmail()]);

        try {
            $this->assertEmailStoredAsWritten($person);
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('exactly as it comes', $failure->getMessage());

            return;
        }

        $this->fail('A normalised address hides a source that compares with case.');
    }

    public function test_a_module_that_normalises_on_purpose_says_so(): void
    {
        $this->normalises = true;
        $person = PersonalDataPerson::make();
        DB::table('personal_data_guests')->insert(['name' => $person->name(), 'email' => $person->normalisedEmail()]);

        $this->assertEmailStoredAsWritten($person);
        $this->addToAssertionCount(1);
    }

    protected function normalisesStoredEmails(): bool
    {
        return $this->normalises;
    }

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        $rows = static fn (PersonalDataSubject $subject): Builder => DB::table('personal_data_guests')
            ->where(static function (Builder $query) use ($subject): void {
                $query->whereRaw('LOWER(TRIM(email)) = ?', [$subject->email()])
                    ->when($subject->userId(), static fn (Builder $query, string $id): Builder => $query->orWhere('user_id', $id));
            });

        return new FakePersonalDataSource(
            'guests.people',
            export: static function (PersonalDataSubject $subject) use ($rows): PersonalDataExportDTO {
                $names = $rows($subject)->pluck('name')->map(static fn (mixed $name): string => (string) $name)->all();

                return $names === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO(['names' => $names], [new PersonalDataRecordDTO('Invitado', ['Nombre' => implode(', ', $names)])]);
            },
            erase: static function (PersonalDataSubject $subject) use ($rows): PersonalDataErasureDTO {
                $rows($subject)->delete();

                return PersonalDataErasureDTO::erased();
            },
        );
    }

    protected function personalDataSourceOwner(): string
    {
        return 'guests';
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        DB::table('personal_data_guests')->insert(['user_id' => $subject->userId(), 'name' => $person->name(), 'email' => $person->email]);
    }

    protected function personalDataTables(): array
    {
        return ['personal_data_guests'];
    }

    protected function storesDataOfEmailsWithoutAccount(): bool
    {
        return true;
    }
}
