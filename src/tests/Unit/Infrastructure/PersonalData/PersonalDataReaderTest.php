<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PersonalData;

use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceErasureDTO;
use App\Application\PersonalData\Enums\PersonalDataReadOutcome;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\PersonalData\PersonalDataReader;
use App\Infrastructure\PersonalData\PersonalDataSourceRegistry;
use Closure;
use Generator;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use stdClass;
use Tests\Support\PersonalData\FakeBatchPersonalDataSource;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\Support\PersonalData\HarmlessJob;
use Tests\Support\PersonalData\OutsideEffects;
use Tests\TestCase;

final class PersonalDataReaderTest extends TestCase
{
    use RefreshDatabase;

    private const string USER_ID = '9f1c2b7e-1d2a-4c3b-8e4f-5a6b7c8d9e0f';

    private PersonalDataSourceRegistry $registry;

    private PersonalDataReader $reader;

    /** @var \ArrayObject<string, mixed> */
    private \ArrayObject $inactiveModules;

    private int $bindings = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $cache = new Repository(new ArrayStore);
        $this->registry = new PersonalDataSourceRegistry($this->app, $cache);
        $this->inactiveModules = new \ArrayObject(['names' => [], 'fails' => false]);
        $this->reader = new PersonalDataReader($this->registry, $this->app, $this->inactiveModules(), $cache);
    }

    public function test_the_reader_is_scoped(): void
    {
        $reader = $this->app->make(PersonalDataReaderInterface::class);

        $this->assertSame($reader, $this->app->make(PersonalDataReaderInterface::class));
        $this->app->forgetScopedInstances();
        $this->assertNotSame($reader, $this->app->make(PersonalDataReaderInterface::class));
    }

    public function test_it_describes_every_source(): void
    {
        $this->register(new FakePersonalDataSource('forum.posts', label: 'Mensajes del foro'), 'forum');
        $this->register(new FakePersonalDataSource('core.account', label: 'Cuenta'));

        $result = $this->reader->describe();

        $this->assertTrue($result->isRead());
        $this->assertSame(['core.account', 'forum.posts'], array_map(static fn ($source): string => $source->key, $result->sources));
        $this->assertSame('Mensajes del foro', $result->sources[1]->label);
        $this->assertSame('forum', $result->sources[1]->module);
        $this->assertContainsOnlyInstancesOf(PersonalDataCategoryDTO::class, $result->sources[0]->categories);
    }

    public function test_a_source_without_categories_fails_the_description(): void
    {
        $this->register(new FakePersonalDataSource('forum.posts', describe: static fn (): array => []), 'forum');
        $this->register(new FakePersonalDataSource('core.account'));

        $result = $this->reader->describe();

        $this->assertSame(PersonalDataReadOutcome::Failed, $result->outcome);
        $this->assertSame([], $result->sources);
        $this->assertSame(['forum.posts'], $result->failedSources);
    }

    public function test_a_source_describing_something_else_than_categories_fails(): void
    {
        $this->register(new FakePersonalDataSource('forum.posts', describe: static fn (): array => [new stdClass]), 'forum');

        $this->assertSame(['forum.posts'], $this->reader->describe()->failedSources);
    }

    public function test_it_exports_every_source_empty_ones_included(): void
    {
        $this->register(new FakePersonalDataSource('forum.posts', export: static fn (PersonalDataSubject $subject): PersonalDataExportDTO => new PersonalDataExportDTO(
            ['posts' => [['id' => 'x', 'user' => $subject->userId()]]],
            [new PersonalDataRecordDTO('Mensaje', ['Texto' => 'Hola'])],
        )), 'forum');
        $this->register(new FakePersonalDataSource('core.mail-preferences'));

        $result = $this->reader->exportFor(PersonalDataSubject::forAccount(self::USER_ID));

        $this->assertTrue($result->isRead());
        $this->assertSame(['core.mail-preferences', 'forum.posts'], array_map(static fn ($export): string => $export->key, $result->exports));
        $this->assertTrue($result->exports[0]->export->isEmpty());
        $this->assertSame(self::USER_ID, $result->exports[1]->export->data['posts'][0]['user']);
    }

    public function test_one_failing_source_fails_the_whole_export(): void
    {
        $log = Log::spy();
        $this->register(new FakePersonalDataSource('forum.posts', export: static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['a' => 'b'], [])), 'forum');
        $this->register(new FakePersonalDataSource('core.account', export: static function (): never {
            throw new RuntimeException('Cannot read guest@example.org');
        }));

        $result = $this->reader->exportFor(PersonalDataSubject::forEmail('guest@example.org'));

        $this->assertSame(PersonalDataReadOutcome::Failed, $result->outcome);
        $this->assertSame([], $result->exports, 'Never part of an export.');
        $this->assertSame(['core.account'], $result->failedSources);
        $log->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $context): bool => ($context['key'] ?? null) === 'core.account'
            && ! str_contains((string) json_encode($context), 'guest@'))->once();
    }

    public function test_a_source_that_cannot_be_offered_fails_every_export(): void
    {
        $this->register(new FakePersonalDataSource('forum.posts'), 'forum');
        $this->register(new FakePersonalDataSource('forum.posts'), 'forum');
        $this->register(new FakePersonalDataSource('core.account'));

        $result = $this->reader->exportFor(PersonalDataSubject::forAccount(self::USER_ID));

        $this->assertFalse($result->isRead());
        $this->assertSame(['forum.posts'], $result->failedSources);
    }

    public function test_one_source_is_exported_alone_or_missing(): void
    {
        $this->register(new FakePersonalDataSource('forum.posts', export: static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['a' => 'b'], [])), 'forum');
        $subject = PersonalDataSubject::forAccount(self::USER_ID);

        $read = $this->reader->exportFrom('forum.posts', $subject);
        $this->assertTrue($read->isRead());
        $this->assertSame(['a' => 'b'], $read->export?->export->data);

        $this->assertSame(PersonalDataReadOutcome::Missing, $this->reader->exportFrom('forum.drafts', $subject)->outcome);
    }

    /** core#1093 */
    public function test_a_source_is_read_batch_by_batch_and_any_other_in_one(): void
    {
        $this->register(new FakeBatchPersonalDataSource('forum.posts', static fn (): array => [self::batch([1, 2]), PersonalDataExportDTO::nothing(), self::batch([3])]), 'forum');
        $this->register(new FakePersonalDataSource('core.account', export: static fn (): PersonalDataExportDTO => self::batch([1, 2, 3])));
        $this->register(new FakePersonalDataSource('core.empty'));

        $this->assertSame([PersonalDataReadOutcome::Read, [[1, 2], [3]]], $this->taken('forum.posts'));
        $this->assertSame([PersonalDataReadOutcome::Read, [[1, 2, 3]]], $this->taken('core.account'));
        $this->assertSame([PersonalDataReadOutcome::Read, []], $this->taken('core.empty'), 'Nothing is no batch.');
        $this->assertSame([PersonalDataReadOutcome::Missing, []], $this->taken('surveys.answers'));
    }

    public function test_a_source_that_fails_half_way_is_failed_after_what_was_taken(): void
    {
        $this->register(new FakeBatchPersonalDataSource('forum.posts', static function (): Generator {
            yield self::batch([1]);
            throw new RuntimeException('ana@example.com');
        }), 'forum');
        $this->register(new FakeBatchPersonalDataSource('core.account', static fn (): never => throw new RuntimeException('ana@example.com')));

        $this->assertSame([PersonalDataReadOutcome::Failed, [[1]]], $this->taken('forum.posts'));
        $this->assertSame([PersonalDataReadOutcome::Failed, []], $this->taken('core.account'));
    }

    public function test_no_batch_is_read_while_another_source_cannot_be_offered(): void
    {
        $this->register(new FakeBatchPersonalDataSource('core.account', static fn (): array => [self::batch([1])]));
        $this->registry->register('tests.not-bound');

        $this->assertSame([PersonalDataReadOutcome::Failed, []], $this->taken('core.account'));
    }

    /** A full disk is nobody's fault: blamed on the source, the administration would fix the wrong thing */
    public function test_what_fails_taking_a_batch_goes_up_and_is_not_blamed_on_the_source(): void
    {
        $this->register(new FakeBatchPersonalDataSource('core.account', static fn (): array => [self::batch([1]), self::batch([2])]));
        $log = Log::spy();

        try {
            $this->reader->readInBatches('core.account', PersonalDataSubject::forEmail('ana@example.com'), static fn (): never => throw new LogicException('disk'));
            $this->fail('It should have gone up.');
        } catch (LogicException) {
            $log->shouldNotHaveReceived('warning');
        }
    }

    /**
     * @return array{0: PersonalDataReadOutcome, 1: list<mixed>}
     */
    private function taken(string $key): array
    {
        $taken = [];
        $outcome = $this->reader->readInBatches($key, PersonalDataSubject::forEmail('ana@example.com'), static function (PersonalDataExportDTO $batch) use (&$taken): void {
            $taken[] = $batch->data['messages'];
        });

        return [$outcome, $taken];
    }

    /**
     * @param  list<int>  $messages
     */
    private static function batch(array $messages): PersonalDataExportDTO
    {
        return new PersonalDataExportDTO(['messages' => $messages], []);
    }

    public function test_a_source_that_cannot_be_offered_is_failed_not_missing(): void
    {
        $this->app->bind('broken-personal-data-source', static fn (): never => throw new RuntimeException('down'));
        $this->registry->register('broken-personal-data-source', 'forum');

        $this->assertSame(PersonalDataReadOutcome::Failed, $this->reader->exportFrom('forum.posts', PersonalDataSubject::forAccount(self::USER_ID))->outcome);
    }

    public function test_it_erases_every_source_with_the_account_last(): void
    {
        $order = [];
        $remember = static function (string $key) use (&$order): Closure {
            return static function () use ($key, &$order): PersonalDataErasureDTO {
                $order[] = $key;

                return PersonalDataErasureDTO::erased();
            };
        };
        $this->register(new FakePersonalDataSource('core.account', erase: $remember('core.account')));
        $this->register(new FakePersonalDataSource('core.zz-last-by-key', erase: $remember('core.zz-last-by-key')));
        $this->register(new FakePersonalDataSource('forum.posts', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedByLaw(now()->addYears(6), 'Ley')), 'forum');

        $result = $this->reader->eraseFor(PersonalDataSubject::forAccount(self::USER_ID));

        $this->assertTrue($result->isRead());
        $this->assertSame(['core.zz-last-by-key', 'core.account'], $order);
        $this->assertSame(['core.account', 'core.zz-last-by-key', 'forum.posts'], array_map(static fn (PersonalDataSourceErasureDTO $erasure): string => $erasure->key, $result->erasures));
        $this->assertSame(PersonalDataErasureOutcome::RetainedByLaw, $result->erasures[2]->erasure->outcome);
    }

    public function test_an_erasure_is_all_or_nothing(): void
    {
        $this->register(new FakePersonalDataSource('core.account', erase: static function (): PersonalDataErasureDTO {
            DB::table('settings')->insert(['id' => (string) Str::uuid(), 'key' => 'personal_data_probe', 'value' => 'erased']);

            return PersonalDataErasureDTO::erased();
        }));
        $this->register(new FakePersonalDataSource('forum.posts', erase: static function (): never {
            throw new RuntimeException('forum down');
        }), 'forum');

        $result = $this->reader->eraseFor(PersonalDataSubject::forAccount(self::USER_ID));

        $this->assertSame(PersonalDataReadOutcome::Failed, $result->outcome);
        $this->assertSame(['forum.posts'], $result->failedSources);
        $this->assertSame([], $result->erasures);
        $this->assertDatabaseMissing('settings', ['key' => 'personal_data_probe']);
    }

    public function test_what_earlier_sources_wrote_is_rolled_back_when_a_later_one_fails(): void
    {
        // Erased in key order before the failing one, and the account last: both writers run first
        $this->register(new FakePersonalDataSource('core.aa-writer', erase: static function (): PersonalDataErasureDTO {
            DB::table('settings')->insert(['id' => (string) Str::uuid(), 'key' => 'personal_data_probe_core', 'value' => 'erased']);

            return PersonalDataErasureDTO::erased();
        }));
        $this->register(new FakePersonalDataSource('events-module.guests', erase: static function (): PersonalDataErasureDTO {
            DB::table('settings')->insert(['id' => (string) Str::uuid(), 'key' => 'personal_data_probe_module', 'value' => 'erased']);

            return PersonalDataErasureDTO::anonymized();
        }), 'events-module');
        $account = new FakePersonalDataSource('core.account');
        $this->register($account);
        $this->register(new FakePersonalDataSource('forum.posts', erase: static fn (): never => throw new RuntimeException('down')), 'forum');

        $result = $this->reader->eraseFor(PersonalDataSubject::forAccount(self::USER_ID));

        $this->assertSame(['forum.posts'], $result->failedSources);
        $this->assertDatabaseMissing('settings', ['key' => 'personal_data_probe_core']);
        $this->assertDatabaseMissing('settings', ['key' => 'personal_data_probe_module']);
        $this->assertSame([], $account->erased, 'The account is never reached once a source failed.');
    }

    public function test_an_erasure_inside_a_transaction_rolls_back_only_its_own_writes(): void
    {
        $this->register(new FakePersonalDataSource('core.account', erase: static function (): PersonalDataErasureDTO {
            DB::table('settings')->insert(['id' => (string) Str::uuid(), 'key' => 'personal_data_probe', 'value' => 'erased']);

            return PersonalDataErasureDTO::erased();
        }));
        $this->register(new FakePersonalDataSource('forum.posts', erase: static fn (): never => throw new RuntimeException('down')), 'forum');

        DB::transaction(function (): void {
            DB::table('settings')->insert(['id' => (string) Str::uuid(), 'key' => 'personal_data_caller', 'value' => 'kept']);
            $this->assertFalse($this->reader->eraseFor(PersonalDataSubject::forAccount(self::USER_ID))->isRead());
        });

        $this->assertDatabaseHas('settings', ['key' => 'personal_data_caller']);
        $this->assertDatabaseMissing('settings', ['key' => 'personal_data_probe']);
    }

    public function test_a_preview_answers_what_the_erasure_would_and_keeps_everything(): void
    {
        $ran = [];
        $this->register(new FakePersonalDataSource('core.account', erase: static function () use (&$ran): PersonalDataErasureDTO {
            DB::table('settings')->where('key', 'personal_data_row')->delete();
            // In a savepoint of its own, as sources write
            DB::transaction(static function () use (&$ran): void {
                DB::table('settings')->insert(['id' => (string) Str::uuid(), 'key' => 'personal_data_probe', 'value' => 'erased']);
                DB::afterCommit(static function () use (&$ran): void {
                    $ran[] = 'file deleted';
                });
            });

            return PersonalDataErasureDTO::erased();
        }));
        $this->register(new FakePersonalDataSource('members.register', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedByLaw(now()->addYears(6), 'Ley de asociaciones'), label: 'Libro de socios'), 'members');
        $this->inactiveModules['names'] = ['surveys'];
        DB::table('settings')->insert(['id' => (string) Str::uuid(), 'key' => 'personal_data_row', 'value' => 'mine']);

        // Whatever the caller does afterwards, its own commit included
        $result = DB::transaction(fn () => $this->reader->previewErasure(PersonalDataSubject::forAccount(self::USER_ID)));

        $this->assertTrue($result->isRead());
        $this->assertSame(['core.account', 'members.register'], array_map(static fn (PersonalDataSourceErasureDTO $erasure): string => $erasure->key, $result->erasures));
        $this->assertSame(['surveys'], $result->inactiveModules);
        $this->assertCount(1, $result->retainedByLaw());
        $this->assertSame('Libro de socios', $result->retainedByLaw()[0]->label);
        $this->assertSame('Ley de asociaciones', $result->retainedByLaw()[0]->erasure->retentionReason);
        $this->assertDatabaseHas('settings', ['key' => 'personal_data_row']);
        $this->assertDatabaseMissing('settings', ['key' => 'personal_data_probe']);
        $this->assertSame([], $ran, 'What waits for the commit never happens.');
        $this->assertSame(1, DB::transactionLevel(), 'Only the test\'s own transaction stays open.');
    }

    /** core#1236: next to what is kept until a day, and never taken for a failure */
    public function test_what_a_source_keeps_without_an_end_is_read_and_previewed(): void
    {
        $this->register(new FakePersonalDataSource('members.register', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedIndefinitely('El libro de socios se conserva.'), label: 'Libro de socios'), 'members');
        $this->register(new FakePersonalDataSource('forum.posts', erase: static fn (): PersonalDataErasureDTO => PersonalDataErasureDTO::retainedByLaw(now()->addYears(6), 'Ley'), label: 'Mensajes'), 'forum');
        $subject = PersonalDataSubject::forAccount(self::USER_ID);

        foreach ([$this->reader->previewErasure($subject), $this->reader->eraseFor($subject)] as $result) {
            $this->assertTrue($result->isRead());
            $this->assertCount(2, $result->retainedByLaw());
            $this->assertSame(['Libro de socios'], array_map(static fn (PersonalDataSourceErasureDTO $kept): string => $kept->label, $result->retainedIndefinitely()));
        }
    }

    /**
     * @param  Closure(): mixed  $act
     */
    #[DataProvider('actsAtOnce')]
    public function test_the_contract_tests_would_catch_a_source_that_acts_at_once(Closure $act, string $noted): void
    {
        Http::fake();
        $this->register(new FakePersonalDataSource('forum.posts', erase: static function () use ($act): PersonalDataErasureDTO {
            $act();

            return PersonalDataErasureDTO::erased();
        }), 'forum');
        $effects = new OutsideEffects($this->app);
        $effects->watch();

        $result = $this->reader->previewErasure(PersonalDataSubject::forAccount(self::USER_ID));

        $this->assertTrue($result->isRead(), 'The source must act and answer, or nothing is proved.');
        $this->assertNotSame(
            [],
            array_filter($effects->found(), static fn (string $effect): bool => str_starts_with($effect, $noted)),
            'Not noted: '.$noted.'. Found: '.implode(', ', $effects->found()),
        );
    }

    /**
     * @return iterable<string, array{Closure(): mixed, string}>
     */
    public static function actsAtOnce(): iterable
    {
        yield 'a file deleted' => [static fn (): bool => Storage::disk('images')->delete('forum/at-once.jpg'), 'file deleted: forum/at-once.jpg'];
        yield 'a job' => [static fn (): mixed => dispatch(new HarmlessJob), 'job '];
        yield 'a mail' => [static fn (): mixed => Mail::raw('Text', static fn (Message $mail): Message => $mail->to('person@example.com')->subject('Subject')), 'mail'];
        yield 'a notification' => [static function (): void {
            NotificationFacade::route('mail', 'person@example.com')->notify(new class extends Notification
            {
                /** @return list<string> */
                public function via(): array
                {
                    return ['mail'];
                }

                public function toMail(): MailMessage
                {
                    return (new MailMessage)->line('Text');
                }
            });
        }, 'notification: '];
        yield 'an HTTP request' => [static fn (): mixed => Http::get('https://provider.example.com/forget'), 'http request'];
    }

    public function test_the_contract_tests_let_a_source_wait_for_the_commit(): void
    {
        $this->register(new FakePersonalDataSource('forum.posts', erase: static function (): PersonalDataErasureDTO {
            DB::afterCommit(static fn (): bool => Storage::disk('images')->delete('forum/waits.jpg'));

            return PersonalDataErasureDTO::erased();
        }), 'forum');
        $effects = new OutsideEffects($this->app);
        $effects->watch();

        $this->reader->previewErasure(PersonalDataSubject::forAccount(self::USER_ID));

        $this->assertSame([], $effects->found());
    }

    public function test_the_account_row_is_held_before_any_source_runs(): void
    {
        /** @var \ArrayObject<int, string> $queries */
        $queries = new \ArrayObject;
        /** @var \ArrayObject<int, list<string>> $before */
        $before = new \ArrayObject;
        $this->register(new FakePersonalDataSource('forum.posts', erase: static function () use ($queries, $before): PersonalDataErasureDTO {
            $before[] = array_values(array_filter($queries->getArrayCopy(), static fn (string $sql): bool => str_contains($sql, 'from "users"')));

            return PersonalDataErasureDTO::erased();
        }), 'forum');
        DB::listen(static function (QueryExecuted $query) use ($queries): void {
            $queries[] = $query->sql;
        });

        foreach (['eraseFor', 'previewErasure'] as $call) {
            foreach ([PersonalDataSubject::forAccount(self::USER_ID), PersonalDataSubject::forEmail('person@example.com')] as $subject) {
                $queries->exchangeArray([]);
                $this->assertTrue($this->reader->{$call}($subject)->isRead());
            }
        }

        // The account's row once each time; an address without an account has none to hold
        $this->assertSame([1, 0, 1, 0], array_map(count(...), $before->getArrayCopy()));
    }

    public function test_a_preview_keeps_what_the_caller_wrote_and_announced(): void
    {
        $ran = [];
        $this->register(new FakePersonalDataSource('core.account'));

        DB::transaction(function () use (&$ran): void {
            DB::table('settings')->insert(['id' => (string) Str::uuid(), 'key' => 'personal_data_caller', 'value' => 'kept']);
            DB::afterCommit(static function () use (&$ran): void {
                $ran[] = 'caller';
            });
            $this->reader->previewErasure(PersonalDataSubject::forAccount(self::USER_ID));
        });

        $this->assertDatabaseHas('settings', ['key' => 'personal_data_caller']);
        $this->assertSame(['caller'], $ran);
    }

    public function test_a_preview_fails_whenever_the_erasure_would(): void
    {
        $this->register(new FakePersonalDataSource('core.account', erase: static function (): PersonalDataErasureDTO {
            DB::table('settings')->insert(['id' => (string) Str::uuid(), 'key' => 'personal_data_probe', 'value' => 'erased']);

            return PersonalDataErasureDTO::erased();
        }));
        $this->register(new FakePersonalDataSource('forum.posts', erase: static fn (): never => throw new RuntimeException('down')), 'forum');

        $result = $this->reader->previewErasure(PersonalDataSubject::forAccount(self::USER_ID));

        $this->assertFalse($result->isRead());
        $this->assertSame(['forum.posts'], $result->failedSources);
        $this->assertSame([], $result->retainedByLaw());
        $this->assertDatabaseMissing('settings', ['key' => 'personal_data_probe']);
        $this->assertSame(1, DB::transactionLevel());
    }

    public function test_nothing_is_erased_while_a_source_cannot_be_offered(): void
    {
        $account = new FakePersonalDataSource('core.account');
        $this->register($account);
        $this->app->bind('broken-personal-data-source', static fn (): never => throw new RuntimeException('down'));
        $this->registry->register('broken-personal-data-source', 'forum');

        $result = $this->reader->eraseFor(PersonalDataSubject::forAccount(self::USER_ID));

        $this->assertSame(['broken-personal-data-source'], $result->failedSources);
        $this->assertSame([], $account->erased, 'No source is asked while one is missing.');
    }

    public function test_a_source_failing_only_once_still_fails_every_call_over_all_sources(): void
    {
        // Fails the first time it is built and works afterwards: one lookup must answer for both
        // what is offered and what is not, or it would be left out of an answer read as whole
        foreach (['describe', 'exportFor', 'eraseFor'] as $call) {
            $state = new \ArrayObject(['builds' => 0]);
            $registry = new PersonalDataSourceRegistry($this->app, new Repository(new ArrayStore));
            $reader = new PersonalDataReader($registry, $this->app, $this->inactiveModules(), new Repository(new ArrayStore));
            $id = 'flaky-personal-data-source-'.$call;
            $this->app->bind($id, static function () use ($state): FakePersonalDataSource {
                if (++$state['builds'] === 1) {
                    throw new RuntimeException('passing failure');
                }

                return new FakePersonalDataSource('forum.posts');
            });
            $registry->register($id, 'forum');

            $result = match ($call) {
                'describe' => $reader->describe(),
                'exportFor' => $reader->exportFor(PersonalDataSubject::forAccount(self::USER_ID)),
                'eraseFor' => $reader->eraseFor(PersonalDataSubject::forAccount(self::USER_ID)),
            };

            $this->assertFalse($result->isRead(), "{$call}() must fail while a source failed in its lookup.");
            $this->assertSame([$id], $result->failedSources);
        }
    }

    public function test_one_source_is_failed_while_another_cannot_be_offered(): void
    {
        $this->register(new FakePersonalDataSource('forum.posts', export: static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['a' => 'b'], [])), 'forum');
        $this->register(new FakePersonalDataSource('game-tables.participants'), 'game-tables');
        $this->register(new FakePersonalDataSource('game-tables.participants'), 'game-tables');

        $this->assertSame(PersonalDataReadOutcome::Failed, $this->reader->exportFrom('forum.posts', PersonalDataSubject::forAccount(self::USER_ID))->outcome);
    }

    public function test_a_source_whose_key_throws_fails_without_the_reader_throwing(): void
    {
        $state = new \ArrayObject(['calls' => 0]);
        $source = new class($state) extends FakePersonalDataSource
        {
            /**
             * @param  \ArrayObject<string, int>  $state
             */
            public function __construct(private readonly \ArrayObject $state)
            {
                parent::__construct('forum.posts');
            }

            public function key(): string
            {
                // The registry reads it once; the reader's own read throws
                if (++$this->state['calls'] > 1) {
                    throw new RuntimeException('key gone');
                }

                return 'forum.posts';
            }
        };
        $this->register($source, 'forum');

        $result = $this->reader->exportFor(PersonalDataSubject::forAccount(self::USER_ID));

        $this->assertSame(['forum.posts'], $result->failedSources);
    }

    public function test_installed_modules_that_are_not_running_are_named_in_every_answer(): void
    {
        $this->inactiveModules['names'] = ['surveys', 'tournaments'];
        $account = new FakePersonalDataSource('core.account');
        $this->register($account);
        $subject = PersonalDataSubject::forAccount(self::USER_ID);

        $description = $this->reader->describe();
        $export = $this->reader->exportFor($subject);
        $erasure = $this->reader->eraseFor($subject);

        // Warned, never blocked: what is running is read and erased
        $this->assertTrue($description->isRead());
        $this->assertTrue($export->isRead());
        $this->assertTrue($erasure->isRead());
        $this->assertCount(1, $account->erased);
        $this->assertSame(['surveys', 'tournaments'], $description->inactiveModules);
        $this->assertSame(['surveys', 'tournaments'], $export->inactiveModules);
        $this->assertSame(['surveys', 'tournaments'], $erasure->inactiveModules);
    }

    public function test_a_module_that_did_not_load_is_named_with_the_sources_that_cannot_be_offered(): void
    {
        $this->inactiveModules['broken'] = ['tournaments'];
        $this->register(new FakePersonalDataSource('forum.posts'), 'forum');
        $this->register(new FakePersonalDataSource('forum.posts'), 'forum');

        $this->assertSame(['forum.posts', 'tournaments'], $this->reader->eraseFor(PersonalDataSubject::forAccount(self::USER_ID))->failedSources);
    }

    /**
     * Walks the reader's own methods, so one added later cannot forget either list.
     */
    public function test_every_answer_over_all_sources_names_inactive_and_undeclared_modules(): void
    {
        $this->inactiveModules['names'] = ['surveys'];
        $this->registry->markUndeclared('tournaments');
        // Turned off while still running: named once, as inactive
        $this->registry->markUndeclared('surveys');
        $this->register(new FakePersonalDataSource('core.account'));
        $checked = [];

        foreach ((new ReflectionClass(PersonalDataReaderInterface::class))->getMethods() as $method) {
            // One source, asked by its key: it says nothing about the others
            if ($method->getName() === 'exportFrom') {
                continue;
            }

            $arguments = array_map(static fn (ReflectionParameter $parameter): PersonalDataSubject => PersonalDataSubject::forAccount(self::USER_ID), $method->getParameters());
            $result = (array) (new ReflectionMethod($this->reader, $method->getName()))->invoke($this->reader, ...$arguments);

            $this->assertSame(PersonalDataReadOutcome::Read, $result['outcome'] ?? null, $method->getName());
            $this->assertSame(['surveys'], $result['inactiveModules'] ?? null, $method->getName().'() must name the inactive modules.');
            $this->assertSame(['tournaments'], $result['undeclaredModules'] ?? null, $method->getName().'() must name the undeclared modules.');
            $checked[] = $method->getName();
        }

        $this->assertContains('describe', $checked);
        $this->assertContains('exportFor', $checked);
        $this->assertContains('eraseFor', $checked);
        $this->assertContains('previewErasure', $checked);
    }

    public function test_without_the_list_of_modules_nothing_looks_complete(): void
    {
        $this->inactiveModules['fails'] = true;
        $account = new FakePersonalDataSource('core.account');
        $this->register($account);
        $subject = PersonalDataSubject::forAccount(self::USER_ID);

        $this->assertSame(['modules'], $this->reader->describe()->failedSources);
        $this->assertSame(['modules'], $this->reader->exportFor($subject)->failedSources);
        $this->assertSame(['modules'], $this->reader->eraseFor($subject)->failedSources);
        $this->assertSame([], $account->erased);
    }

    private function inactiveModules(): InactiveModulesInterface
    {
        $state = $this->inactiveModules;

        return new readonly class($state) implements InactiveModulesInterface
        {
            /**
             * @param  \ArrayObject<string, mixed>  $state
             */
            public function __construct(private \ArrayObject $state) {}

            public function names(): array
            {
                return $this->read()->inactive;
            }

            public function read(): ModulesNotRunningDTO
            {
                if ($this->state['fails'] === true) {
                    throw new RuntimeException('modules table unreadable');
                }

                return new ModulesNotRunningDTO($this->state['names'], $this->state['broken'] ?? []);
            }
        };
    }

    private function register(FakePersonalDataSource $source, ?string $module = null): void
    {
        $id = 'personal-data-source-'.++$this->bindings;
        // A shared instance, so the test can look at what it was asked
        $this->app->instance($id, $source);
        $this->registry->register($id, $module);
    }
}
