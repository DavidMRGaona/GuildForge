<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /** @var (Closure(Builder): PersonalDataErasureDTO)|null what the source does instead of deleting the rows */
    private ?Closure $erase = null;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('personal_data_guests', static function (Blueprint $table): void {
            $table->id();
            $table->string('user_id')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->date('kept_until')->nullable();
            $table->timestamp('anonymized_at')->nullable();
            $table->timestamp('updated_at')->nullable();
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

    /**
     * core#1121: what is retained loses its link to the person, so the second time nothing is found.
     */
    public function test_a_second_erasure_may_answer_erased_for_what_it_no_longer_recognises(): void
    {
        $answers = [];
        $this->erase = static function (Builder $rows) use (&$answers): PersonalDataErasureDTO {
            $erasure = $rows->update(['user_id' => null, 'email' => null]) > 0
                ? PersonalDataErasureDTO::retainedByLaw(now()->addYear(), 'Consta en el acta de la junta.')
                : PersonalDataErasureDTO::erased();
            $answers[] = $erasure->outcome;

            return $erasure;
        };

        $this->test_personal_data_erasure_can_run_twice();

        $this->assertSame([PersonalDataErasureOutcome::RetainedByLaw, PersonalDataErasureOutcome::Erased], $answers);
        $this->assertSame(1, DB::table('personal_data_guests')->count(), 'What is retained stays.');
    }

    /** core#1236: no day to give, but always why; what it keeps is still only the columns it declares */
    public function test_a_source_may_keep_something_without_an_end(): void
    {
        $this->erase = (static fn (Builder $rows): PersonalDataErasureDTO => $rows->update(['user_id' => null, 'email' => null]) > 0
            ? PersonalDataErasureDTO::retainedIndefinitely('Consta en el acta de la junta.')
            : PersonalDataErasureDTO::erased());

        $this->test_personal_data_erasure_can_run_twice();

        $this->assertSame(1, DB::table('personal_data_guests')->count(), 'What is retained stays.');
    }

    /** core#1165: the day is only the earliest one */
    public function test_a_source_may_keep_something_at_least_until_a_day(): void
    {
        $this->erase = (static fn (Builder $rows): PersonalDataErasureDTO => $rows->update(['user_id' => null, 'email' => null]) > 0
            ? PersonalDataErasureDTO::retainedAtLeastUntil(now()->addYear(), 'El cargo sigue vigente.')
            : PersonalDataErasureDTO::erased());

        $this->test_personal_data_erasure_can_run_twice();

        $this->assertSame(1, DB::table('personal_data_guests')->count(), 'What is retained stays.');
    }

    /**
     * What only whoever answers may read, told to the person by mistake.
     *
     * @return iterable<string, array{PersonalDataErasureDTO|PersonalDataExportDTO}>
     */
    public static function notesThatReachThePerson(): iterable
    {
        $note = 'Hay "tres" fichas en Contactos.';
        $day = CarbonImmutable::parse('2050-03-01');

        yield 'in the reason' => [PersonalDataErasureDTO::needsReview($day, 'Varias personas. '.$note, $note)];
        yield 'in the JSON data' => [PersonalDataExportDTO::needsReview($note, new PersonalDataRecordDTO('Ficha', []), $note)];
        yield 'in the title of the record' => [PersonalDataExportDTO::needsReview('Varias personas.', new PersonalDataRecordDTO($note, []), $note)];
        yield 'in a field of the record' => [PersonalDataExportDTO::needsReview('Varias personas.', new PersonalDataRecordDTO('Ficha', ['Aviso' => $note]), $note)];
    }

    #[DataProvider('notesThatReachThePerson')]
    public function test_a_note_for_whoever_answers_that_reaches_the_person_is_refused(PersonalDataErasureDTO|PersonalDataExportDTO $answer): void
    {
        try {
            $this->assertPersonalDataNoteStaysApart($answer);
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('only whoever answers', $failure->getMessage());

            return;
        }

        $this->fail('The person would read a note that is not for them.');
    }

    public function test_a_note_apart_from_what_the_person_reads_passes(): void
    {
        $this->assertPersonalDataNoteStaysApart(PersonalDataErasureDTO::needsReview(CarbonImmutable::parse('2050-03-01'), 'Varias personas.', 'Hay tres fichas.'));
        $this->assertPersonalDataNoteStaysApart(PersonalDataExportDTO::needsReview('Varias personas.', new PersonalDataRecordDTO('Ficha', []), 'Hay tres fichas.'));
        $this->assertPersonalDataNoteStaysApart(PersonalDataExportDTO::nothing());
    }

    /**
     * core#1381: what a source says when something is left to review is what it did.
     *
     * @return iterable<string, array{Closure(Builder): mixed, bool, array<string, list<string>>}>
     */
    public static function reviewsThatSayWhatWasDone(): iterable
    {
        yield 'nothing was touched' => [static fn (): null => null, false, []];
        yield 'only saved again' => [static fn (Builder $rows): int => $rows->update(['updated_at' => now()->addHour()]), false, []];
        yield 'all but a part went' => [static fn (Builder $rows): int => $rows->update(['user_id' => null, 'email' => null]), true, ['personal_data_guests' => ['name']]];
    }

    /**
     * @param  Closure(Builder): mixed  $write
     * @param  array<string, list<string>>  $left
     */
    #[DataProvider('reviewsThatSayWhatWasDone')]
    public function test_a_review_that_says_what_was_done_passes(Closure $write, bool $restErased, array $left): void
    {
        $this->assertTrue($this->reviewAfter($write, $restErased, $left)->needsReview);
    }

    /**
     * @return iterable<string, array{Closure(Builder): mixed, bool, array<string, list<string>>, string}>
     */
    public static function reviewsThatSayOtherwise(): iterable
    {
        $forget = static fn (Builder $rows): int => $rows->update(['user_id' => null, 'email' => null]);

        yield 'something went and it is not said' => [$forget, false, [], 'say so with restErased'];
        yield 'nothing went and it says so' => [static fn (): null => null, true, ['personal_data_guests' => ['name', 'email']], 'but nothing was'];
        yield 'everything went and nothing is left to look into' => [static fn (Builder $rows): int => $rows->delete(), true, ['personal_data_guests' => ['name']], 'left nothing to look into'];
        yield 'more is left than it declares' => [static fn (Builder $rows): int => $rows->update(['name' => 'Anónimo']), true, ['personal_data_guests' => ['name']], 'and eraseFor() says that the rest was erased'];
    }

    /**
     * @param  Closure(Builder): mixed  $write
     * @param  array<string, list<string>>  $left
     */
    #[DataProvider('reviewsThatSayOtherwise')]
    public function test_a_review_that_says_otherwise_is_refused(Closure $write, bool $restErased, array $left, string $why): void
    {
        try {
            $this->reviewAfter($write, $restErased, $left);
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString($why, $failure->getMessage());

            return;
        }

        $this->fail('The panel would tell something that did not happen.');
    }

    public function test_an_answer_that_waits_for_nobody_is_no_review(): void
    {
        $person = PersonalDataPerson::make();
        $this->seedPersonalData(PersonalDataSubject::forEmail($person->email), $person);

        try {
            $this->assertPersonalDataReviewIsTrue(PersonalDataSubject::forEmail($person->email), $person);
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('needsReview()', $failure->getMessage());

            return;
        }

        $this->fail('Nothing is left to review.');
    }

    public function test_saving_again_what_a_row_already_held_is_no_change(): void
    {
        $this->erase = static function (Builder $rows): PersonalDataErasureDTO {
            $rows->update(['name' => 'Anónimo', 'updated_at' => now()]);

            return PersonalDataErasureDTO::anonymized();
        };

        $this->test_personal_data_erasure_can_run_twice();
    }

    public function test_a_second_erasure_never_starts_keeping_what_the_first_did_not(): void
    {
        $calls = 0;
        $this->erase = static function () use (&$calls): PersonalDataErasureDTO {
            return ++$calls === 1 ? PersonalDataErasureDTO::anonymized() : PersonalDataErasureDTO::retainedByLaw(now()->addYear(), 'Consta en el acta de la junta.');
        };

        try {
            $this->test_personal_data_erasure_can_run_twice();
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('must not say it keeps', $failure->getMessage());

            return;
        }

        $this->fail('A second answer that keeps more than the first must not pass.');
    }

    /**
     * @return iterable<string, array{Closure(Builder): mixed}>
     */
    public static function whatASecondErasureMustNotDo(): iterable
    {
        yield 'writing another value' => [static fn (Builder $rows): int => $rows->update(['name' => bin2hex(random_bytes(8))])];
        yield 'deleting what the first one kept' => [static function (Builder $rows): void {
            if ($rows->clone()->where('name', 'Anónimo')->delete() === 0) {
                $rows->update(['name' => 'Anónimo']);
            }
        }];
        yield 'starting the wait again' => [static fn (Builder $rows): int => $rows->update(['kept_until' => now()->addYears(6)])];
        yield 'noting again when it was erased' => [static fn (Builder $rows): int => $rows->update(['name' => 'Anónimo', 'anonymized_at' => now()])];
        yield 'adding a row each time' => [static fn (): bool => DB::table('personal_data_guests')->insert(['name' => 'Borrado'])];
    }

    /**
     * @param  Closure(Builder): mixed  $write
     */
    #[DataProvider('whatASecondErasureMustNotDo')]
    public function test_a_second_erasure_that_changes_something_is_refused(Closure $write): void
    {
        $this->erase = static function (Builder $rows) use ($write): PersonalDataErasureDTO {
            $write($rows);

            return PersonalDataErasureDTO::anonymized();
        };

        try {
            $this->test_personal_data_erasure_can_run_twice();
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('second eraseFor()', $failure->getMessage());

            return;
        }

        $this->fail('A second erasure that writes something must not pass.');
    }

    /**
     * @param  Closure(Builder): mixed  $write
     * @param  array<string, list<string>>  $left
     */
    private function reviewAfter(Closure $write, bool $restErased, array $left): PersonalDataErasureDTO
    {
        $this->erase = static function (Builder $rows) use ($write, $restErased): PersonalDataErasureDTO {
            $write($rows);

            return PersonalDataErasureDTO::needsReview(CarbonImmutable::now()->addMonth(), 'No se sabe de quién es.', restErased: $restErased);
        };
        $person = PersonalDataPerson::make();
        $subject = PersonalDataSubject::forEmail($person->email);
        $this->seedPersonalData($subject, $person);

        return $this->assertPersonalDataReviewIsTrue($subject, $person, $left);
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
            erase: function (PersonalDataSubject $subject) use ($rows): PersonalDataErasureDTO {
                if ($this->erase instanceof Closure) {
                    return ($this->erase)($rows($subject));
                }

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
