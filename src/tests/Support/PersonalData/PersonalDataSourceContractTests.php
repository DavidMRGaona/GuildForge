<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\PersonalData\Contracts\ExportsPersonalDataInBatches;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataAttachmentDTO;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\PersonalData\Enums\PersonalDataReadOutcome;
use App\Application\PersonalData\PersonalDataBatches;
use App\Application\PersonalData\Services\PersonalDataBatchReaderInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSourceKey;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Http\Message\StreamInterface;

/**
 * What every personal data source must do (core#1055). Extend PersonalDataSourceTestCase, which
 * enables the module before each test, and say how to build the source, how to store a person's data
 * and in which tables it ends up:
 *
 *     final class ParticipantsPersonalDataSourceTest extends PersonalDataSourceTestCase
 *     {
 *         protected ?string $moduleName = 'game-tables';
 *
 *         protected function personalDataSource(): PersonalDataSourceInterface
 *         {
 *             return $this->app->make(ParticipantsPersonalDataSource::class);
 *         }
 *
 *         protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
 *         {
 *             // A participant of the account (or, for an email subject, a guest), with the
 *             // person's first name, last name, email and phone wherever the module copies them
 *         }
 *
 *         protected function personalDataTables(): array
 *         {
 *             return ['gametables_participants', 'gametables_status_history'];
 *         }
 *     }
 *
 * The account subjects come with an account of the person (its name, public name and verified
 * address are the person's) and carry its verified address, as the core builds them. The person's
 * address comes with capitals and spaces around: store it as it comes. What is seeded must show up
 * in personalDataTables() (a name, the address, the phone or the account's id). After eraseFor()
 * none of the person's first name, last name, address or phone digits may be left in any column of
 * those tables, except the columns of retainedPersonalDataColumns() when the source answers
 * RetainedByLaw. Columns cast as `encrypted` hold ciphertext and are not searched: check them in the
 * module's own test. Another person's data must stay. Test methods start with `test_personal_data_`
 * so they never clash with the class's own.
 */
trait PersonalDataSourceContractTests
{
    /** The source under test, built from the container as the core builds it */
    abstract protected function personalDataSource(): PersonalDataSourceInterface;

    /** The module that registers the source (`core` for the core's own) */
    abstract protected function personalDataSourceOwner(): string;

    /**
     * Stores this source's data of the subject: for an account subject, rows of that account; for an
     * email subject (only when storesDataOfEmailsWithoutAccount()), rows of a guest with that address.
     * Use the person's names, address and phone wherever the module copies them.
     */
    abstract protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void;

    /**
     * Every table the source keeps personal data in.
     *
     * @return list<string>
     */
    abstract protected function personalDataTables(): array;

    /** Whether the source keeps data of people without an account (guests, external contacts) */
    protected function storesDataOfEmailsWithoutAccount(): bool
    {
        return false;
    }

    /**
     * Columns that keep naming the person when eraseFor() answers RetainedByLaw (the members'
     * register), until a day or without an end, table => columns. Every other column of every declared table is still checked.
     *
     * @return array<string, list<string>>
     */
    protected function retainedPersonalDataColumns(): array
    {
        return [];
    }

    /**
     * Whether the module stores guests' addresses already normalised (trimmed, lower case) on
     * purpose. Say so only when its own code does it on every write: otherwise the seed must store
     * the address as the guest typed it, or a source that compares with case would pass.
     */
    protected function normalisesStoredEmails(): bool
    {
        return false;
    }

    /** An account of the person, verified, and its subject as the core builds it */
    protected function personalDataAccountSubject(PersonalDataPerson $person): PersonalDataSubject
    {
        $user = UserModel::factory()->create([
            'name' => $person->name(),
            'display_name' => $person->name(),
            'email' => $person->normalisedEmail(),
            'email_verified_at' => now(),
        ]);

        return PersonalDataSubject::forAccount((string) $user->id, $person->normalisedEmail());
    }

    /**
     * For a source that cannot always tell whose something is (core#1059): store that case first, as in the
     * module's own test, and this erases it as the core does and checks that needsReview() says what was
     * done, since the panel, the notices and the answer for the person repeat it. Without `restErased` no row
     * may change; with it (core#1381) something went, and what names the person is only in `$left`, the
     * columns of what could not be told apart (table => columns). There must be something there: a source
     * that erased everything answers erased().
     *
     * @param  array<string, list<string>>  $left
     */
    protected function assertPersonalDataReviewIsTrue(PersonalDataSubject $subject, PersonalDataPerson $person, array $left = []): PersonalDataErasureDTO
    {
        $before = $this->rowsOf($this->personalDataTables(), ['updated_at']);
        $erasure = $this->erasePersonalData($subject);
        $after = $this->rowsOf($this->personalDataTables(), ['updated_at']);

        $this->assertTrue($erasure->needsReview, 'The source must answer needsReview() for what it cannot tell whose it is.');
        $this->assertErasureIsValid($erasure);

        if (! $erasure->restErased) {
            $this->assertSame($before, $after, 'eraseFor() changed something and the panel would tell that nobody touched anything: say so with restErased.');

            return $erasure;
        }

        $this->assertNotSame($before, $after, 'eraseFor() says that the rest was erased, but nothing was.');

        foreach ($this->personalDataTables() as $table) {
            foreach ($this->personalDataLeftIn($table, $person, $left[$table] ?? []) as $found) {
                $this->fail("Table '{$table}' still holds the person's {$found}, and eraseFor() says that the rest was erased.");
            }
        }

        // Nothing is outside $left by now, so whatever is found is in it
        $this->assertNotSame(
            [],
            array_merge(...array_map(fn (string $table): array => $this->personalDataLeftIn($table, $person, []), $this->personalDataTables())),
            'eraseFor() asks for a review and left nothing to look into: answer erased() or anonymized().',
        );

        return $erasure;
    }

    /**
     * The note a review carries for whoever answers the request (core#1165) is in nothing the person gets.
     * Checked on every answer these tests ask for; a source that uses it also calls this with the answers
     * of its own test for the case it cannot tell.
     */
    protected function assertPersonalDataNoteStaysApart(PersonalDataErasureDTO|PersonalDataExportDTO $answer): void
    {
        if ($answer->forStaff === null) {
            return;
        }

        $told = $answer instanceof PersonalDataErasureDTO ? [$answer->retentionReason] : [$answer->data];

        foreach ($answer instanceof PersonalDataExportDTO ? $answer->records : [] as $record) {
            $told[] = $record->title;
            $told[] = array_keys($record->fields);
            $told[] = $record->fields;
        }

        array_walk_recursive($told, fn (mixed $text) => $this->assertStringNotContainsString(
            trim($answer->forStaff),
            (string) $text,
            'The person would read a note that only whoever answers the request may read.',
        ));
    }

    /**
     * What the source hands over, all at once. One that also does it in batches (core#1093) must give the
     * same, in the same order: the core reads the batches.
     */
    private function personalDataExportedFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $source = $this->personalDataSource();
        $export = $source->exportFor($subject);

        if ($source instanceof ExportsPersonalDataInBatches) {
            $joined = PersonalDataBatches::collect($source->exportInBatches($subject));

            $this->assertSame($export->data, $joined->data, 'exportInBatches() must give the data exportFor() gives.');
            $this->assertEquals($this->personalDataRecordsOf($export), $this->personalDataRecordsOf($joined), 'exportInBatches() must give the records exportFor() gives.');
            $this->assertSame([$export->needsReview, $export->forStaff], [$joined->needsReview, $joined->forStaff], 'exportInBatches() must need a review when exportFor() does.');
        }

        return $export;
    }

    /**
     * The records with their files as values, since what opens a file (core#1155) is new each time.
     *
     * @return list<array{string, array<string, string>, list<array{string, string, int}>}>
     */
    private function personalDataRecordsOf(PersonalDataExportDTO $export): array
    {
        return array_map(static fn (PersonalDataRecordDTO $record): array => [
            $record->title,
            $record->fields,
            array_map(static fn (PersonalDataAttachmentDTO $file): array => [$file->name, $file->contentType, $file->bytes], $record->attachments),
        ], $export->records);
    }

    /**
     * Each file the source hands over (core#1155) was just stored: it is there, and takes what it says.
     */
    private function assertPersonalDataFilesCanBeRead(PersonalDataExportDTO $export): void
    {
        foreach ($export->attachments() as $file) {
            $content = $file->open();
            $this->assertNotNull($content, 'A file of the person that was stored must open.');
            $read = $content instanceof StreamInterface ? (string) $content : stream_get_contents($content);
            $this->assertSame($file->bytes, strlen((string) $read), 'A file of the person must take exactly the bytes its source says.');
        }
    }

    public function test_personal_data_source_key_belongs_to_its_owner(): void
    {
        $source = $this->personalDataSource();
        $key = PersonalDataSourceKey::tryFrom($source->key());

        $this->assertInstanceOf(PersonalDataSourceKey::class, $key, 'The key must be `<module>.<thing>`.');
        $this->assertSame($this->personalDataSourceOwner(), $key->owner(), 'The key must start with the module that registers it.');
        $this->assertNotSame('', trim($source->label()), 'The source needs a label.');
    }

    public function test_personal_data_source_is_registered_and_read_by_the_core(): void
    {
        $source = $this->personalDataSource();

        $this->assertNotNull(
            $this->app->make(PersonalDataSourceRegistryInterface::class)->find($source->key()),
            'Return the class from registerPersonalDataSources().',
        );

        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);

        $this->assertTrue(
            $this->app->make(PersonalDataReaderInterface::class)->exportFrom($source->key(), $subject)->isRead(),
            'The core could not read its export: see the warning in the log.',
        );
        $this->assertSame(
            PersonalDataReadOutcome::Read,
            $this->app->make(PersonalDataBatchReaderInterface::class)->readInBatches($source->key(), $subject, static fn (): null => null),
            'The core could not read its export batch by batch: see the warning in the log.',
        );
    }

    public function test_personal_data_tables_are_declared(): void
    {
        $tables = $this->personalDataTables();

        $this->assertNotSame([], $tables, 'Declare every table the source keeps personal data in.');

        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), "Table '{$table}' does not exist.");
        }

        foreach ($this->retainedPersonalDataColumns() as $table => $columns) {
            $this->assertContains($table, $tables, "Retained table '{$table}' is not one of personalDataTables().");
            $this->assertNotSame([], $columns);

            foreach ($columns as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column), "Retained column '{$table}.{$column}' does not exist.");
            }
        }
    }

    public function test_personal_data_description_is_valid(): void
    {
        $categories = $this->personalDataSource()->describe();

        $this->assertNotSame([], $categories, 'Describe at least one kind of personal data.');
        $this->assertContainsOnlyInstancesOf(PersonalDataCategoryDTO::class, $categories);
    }

    public function test_personal_data_export_holds_what_it_keeps(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);

        $this->assertExportsSomething($subject);
    }

    /**
     * The person reads this page: a translation key nobody resolved, the key of a mail category or a
     * stored value like `pending_review` means nothing to them. Such values belong in the JSON data only.
     */
    public function test_personal_data_readable_version_holds_no_technical_values(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);
        $source = $this->personalDataSource();

        $texts = [$source->label()];
        foreach ($source->describe() as $category) {
            $texts[] = $category->label;
            $texts[] = $category->purpose;
        }
        foreach ($source->exportFor($subject)->records as $record) {
            array_push($texts, $record->title, ...array_keys($record->fields), ...array_values($record->fields));
        }

        foreach ($texts as $text) {
            $this->assertSame([], $this->technicalValuesIn((string) $text), "The readable version shows «{$text}»: translate it, and keep the stored value for the JSON data.");
        }
    }

    public function test_personal_data_export_never_holds_somebody_else(): void
    {
        $person = PersonalDataPerson::make();
        $this->seedPersonalData($this->personalDataAccountSubject($person), $person);

        $stranger = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $export = $this->personalDataExportedFor($stranger);
        $this->assertCount(0, $export->attachments(), 'No file of another person is handed over.');

        $this->assertSame([], $this->personalDataNamedIn(json_encode($export->data).json_encode($export->records), $person), 'Nothing of another person is handed over.');
        $this->assertTrue($this->personalDataExportedFor(PersonalDataSubject::forEmail(PersonalDataPerson::make()->email))->isEmpty());
    }

    public function test_personal_data_erasure_leaves_nothing_that_names_the_person(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);

        $this->assertErasesEverything($subject, $person);
    }

    /**
     * The second call, on another day, neither fails nor changes anything stored: a date it moves (until
     * when something is kept, when it was erased) would start the wait again each time. Only `updated_at`
     * may move, since a row may be saved again with what it already held. Its answer may be another one
     * (core#1121): a source that keeps something without noting whose it was no longer finds it, and
     * says erased(). It never starts keeping what the first call did not.
     */
    public function test_personal_data_erasure_can_run_twice(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);
        $first = $this->erasePersonalData($subject);
        $this->assertErasureIsValid($first);
        $once = $this->rowsOf($this->personalDataTables(), ['updated_at']);

        $this->travel(1)->days();
        $second = $this->erasePersonalData($subject);
        $this->assertErasureIsValid($second);

        $this->assertSame($once, $this->rowsOf($this->personalDataTables(), ['updated_at']), 'A second eraseFor() must leave every row as the first one left it, dates included (only updated_at may move).');

        if ($first->outcome !== PersonalDataErasureOutcome::RetainedByLaw) {
            $this->assertNotSame(PersonalDataErasureOutcome::RetainedByLaw, $second->outcome, 'A second eraseFor() must not say it keeps what the first one did not.');
        }
    }

    /**
     * The core previews an erasure before somebody confirms it (core#1057): it runs eraseFor() and
     * rolls it back, so anything done outside the database at once would happen for real.
     */
    public function test_personal_data_erasure_can_be_previewed_without_leaving_a_trace(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);
        $tables = [...$this->personalDataTables(), 'users'];
        $before = $this->rowsOf($tables);

        $effects = new OutsideEffects($this->app);
        $effects->watch();
        $this->app->forgetInstance(PersonalDataReaderInterface::class);
        $previewed = $this->app->make(PersonalDataReaderInterface::class)->previewErasure($subject);
        $found = $effects->found();

        $this->assertTrue($previewed->isRead(), 'The core could not preview its erasure: see the warning in the log.');
        $this->assertSame([], $found, 'eraseFor() must leave everything outside the database for after the commit.');
        $this->assertSame($before, $this->rowsOf($tables), 'A preview keeps every row as it was.');
    }

    public function test_personal_data_of_an_email_without_account_is_exported_and_erased(): void
    {
        if (! $this->storesDataOfEmailsWithoutAccount()) {
            // Nothing to find for an address with no account; asking must not fail
            $this->assertTrue($this->personalDataExportedFor(PersonalDataSubject::forEmail(PersonalDataPerson::make()->email))->isEmpty());
            $this->assertErasureIsValid($this->erasePersonalData(PersonalDataSubject::forEmail(PersonalDataPerson::make()->email)));

            return;
        }

        $person = PersonalDataPerson::make();
        // Stored as the guest typed it, with capitals and spaces: compared without either
        $subject = PersonalDataSubject::forEmail($person->email);
        $this->seedPersonalData($subject, $person);
        $this->assertEmailStoredAsWritten($person);

        $this->assertExportsSomething($subject);
        $this->assertErasesEverything($subject, $person);
    }

    /**
     * Words of the text that are translation keys (`mail.preferences.….label`, `module::group.key`), keys
     * of mail categories (`core.messages`) or stored values in snake case (`pending_review`). A stored
     * value of a single word (`draft`) looks like any other word and is not found here.
     *
     * @return list<string>
     */
    private function technicalValuesIn(string $text): array
    {
        $groups = array_map(static fn (string $file): string => basename($file, '.php'), glob(lang_path('es/*.php')) ?: []);
        $categories = $this->app->make(MailCategoryRegistryInterface::class);

        return array_values(array_filter(
            preg_split('/[\s,;()«»"·]+/u', $text, flags: PREG_SPLIT_NO_EMPTY) ?: [],
            static fn (string $word): bool => preg_match('/^[a-z0-9-]+::[\w.-]+$/', $word) === 1
                || preg_match('/^[a-z]+(?:_[a-z0-9]+)+$/', $word) === 1
                || (preg_match('/^([a-z_]+)(?:\.[\w-]+)+$/', $word, $match) === 1 && in_array($match[1], $groups, true))
                || $categories->find($word) !== null,
        ));
    }

    private function assertExportsSomething(PersonalDataSubject $subject): void
    {
        $export = $this->personalDataExportedFor($subject);

        $this->assertPersonalDataNoteStaysApart($export);
        $this->assertPersonalDataFilesCanBeRead($export);
        $this->assertFalse($export->isEmpty(), 'What was stored is handed over.');
        $this->assertNotSame([], $export->data, 'The JSON version holds the data.');
        $this->assertNotSame([], $export->records, 'The readable version holds the data.');
        $this->assertJson((string) json_encode($export->data));
    }

    private function assertErasesEverything(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $other = PersonalDataPerson::make();
        $otherSubject = $subject->isAccount() ? $this->personalDataAccountSubject($other) : PersonalDataSubject::forEmail($other->email);
        $this->seedPersonalData($otherSubject, $other);

        $this->assertSeededIntoDeclaredTables($subject, $person);

        $erasure = $this->erasePersonalData($subject);
        $this->assertErasureIsValid($erasure);

        $retained = $erasure->outcome === PersonalDataErasureOutcome::RetainedByLaw ? $this->retainedPersonalDataColumns() : [];

        foreach ($this->personalDataTables() as $table) {
            foreach ($this->personalDataLeftIn($table, $person, $retained[$table] ?? []) as $found) {
                $this->fail("Table '{$table}' still holds the person's {$found} after eraseFor().");
            }
        }

        $after = $this->personalDataExportedFor($subject);

        if ($erasure->outcome === PersonalDataErasureOutcome::Erased) {
            $this->assertTrue($after->isEmpty(), 'Nothing is handed over once erased.');
        } elseif ($erasure->outcome === PersonalDataErasureOutcome::Anonymized) {
            $this->assertSame([], $this->personalDataNamedIn(json_encode($after->data).json_encode($after->records), $person), 'Nothing handed over names the person once anonymized.');
        }

        $this->assertFalse($this->personalDataExportedFor($otherSubject)->isEmpty(), "Another person's data must stay.");
    }

    private function assertErasureIsValid(PersonalDataErasureDTO $erasure): void
    {
        if ($erasure->outcome !== PersonalDataErasureOutcome::RetainedByLaw) {
            return;
        }

        // Without an end (retainedIndefinitely(), core#1236) there is no date to check
        if (! $erasure->isRetainedIndefinitely()) {
            $this->assertTrue($erasure->retainedUntil?->isFuture(), 'RetainedByLaw is kept until a day still to come.');
        }

        $this->assertNotSame('', trim((string) $erasure->retentionReason), 'RetainedByLaw needs the reason the person is told.');
        $this->assertPersonalDataNoteStaysApart($erasure);
    }

    /** As the core runs it: inside a transaction */
    private function erasePersonalData(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        return DB::transaction(fn (): PersonalDataErasureDTO => $this->personalDataSource()->eraseFor($subject));
    }

    /**
     * What was stored must be where the source says: its name, address or phone, or the account's
     * id, in one of the declared tables. Otherwise the scan after the erasure would prove nothing.
     */
    private function assertSeededIntoDeclaredTables(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        foreach ($this->personalDataTables() as $table) {
            if ($this->personalDataLeftIn($table, $person, []) !== []) {
                return;
            }

            if ($subject->isAccount() && $this->tableHolds($table, (string) $subject->userId())) {
                return;
            }
        }

        $this->fail('seedPersonalData() stored nothing of the person in personalDataTables(): declare the tables it writes.');
    }

    /**
     * A seed that stores $subject->email() would hide a source that compares with case or spaces.
     */
    private function assertEmailStoredAsWritten(PersonalDataPerson $person): void
    {
        $expected = $this->normalisesStoredEmails() ? $person->normalisedEmail() : $person->email;

        foreach ($this->personalDataTables() as $table) {
            foreach (DB::table($table)->get() as $row) {
                foreach ((array) $row as $value) {
                    if (is_string($value) && str_contains($value, $expected)) {
                        return;
                    }
                }
            }
        }

        $this->fail('seedPersonalData() must store $person->email exactly as it comes, capitals and spaces included. If the module normalises addresses on every write, say so with normalisesStoredEmails().');
    }

    /**
     * @param  list<string>  $tables
     * @param  list<string>  $exceptColumns
     * @return array<string, list<string>>
     */
    private function rowsOf(array $tables, array $exceptColumns = []): array
    {
        $rows = [];

        foreach ($tables as $table) {
            $rows[$table] = array_map(static fn (object $row): string => serialize(array_map(
                static fn (mixed $value): mixed => is_resource($value) ? stream_get_contents($value) : $value,
                array_diff_key((array) $row, array_flip($exceptColumns)),
            )), array_values(DB::table($table)->get()->all()));
            sort($rows[$table]);
        }

        return $rows;
    }

    private function tableHolds(string $table, string $needle): bool
    {
        foreach (DB::table($table)->get() as $row) {
            foreach ((array) $row as $value) {
                if (is_scalar($value) && str_contains(strtolower((string) $value), strtolower($needle))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What of the person is still somewhere in the table, outside the columns retained by law.
     * Columns cast as `encrypted` hold ciphertext and are never found here: a module that keeps
     * personal data in one checks it in its own test.
     *
     * @param  list<string>  $retainedColumns
     * @return list<string>
     */
    private function personalDataLeftIn(string $table, PersonalDataPerson $person, array $retainedColumns): array
    {
        $found = [];

        foreach (DB::table($table)->get() as $row) {
            foreach ((array) $row as $column => $value) {
                if (in_array($column, $retainedColumns, true)) {
                    continue;
                }

                if (is_resource($value)) {
                    $value = stream_get_contents($value);
                }

                if (is_scalar($value)) {
                    foreach ($this->personalDataNamedIn((string) $value, $person) as $what) {
                        $found[$what] = $what;
                    }
                }
            }
        }

        return array_values($found);
    }

    /**
     * Which of the person's first name, last name, email and phone the text holds.
     *
     * @return list<string>
     */
    private function personalDataNamedIn(string|false $text, PersonalDataPerson $person): array
    {
        $text = strtolower((string) $text);
        $found = [];

        foreach (['first name' => $person->firstName, 'last name' => $person->lastName, 'email' => $person->normalisedEmail()] as $what => $needle) {
            if (str_contains($text, strtolower($needle))) {
                $found[] = $what;
            }
        }

        if (str_contains((string) preg_replace('/\D/', '', $text), $person->phoneDigits())) {
            $found[] = 'phone';
        }

        return $found;
    }
}
