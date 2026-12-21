<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\PersonalData;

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
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\TestCase;

final class PersonalDataReaderTest extends TestCase
{
    use RefreshDatabase;

    private const string USER_ID = '9f1c2b7e-1d2a-4c3b-8e4f-5a6b7c8d9e0f';

    private PersonalDataSourceRegistry $registry;

    private PersonalDataReader $reader;

    private int $bindings = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $cache = new Repository(new ArrayStore);
        $this->registry = new PersonalDataSourceRegistry($this->app, $cache);
        $this->reader = new PersonalDataReader($this->registry, $this->app, $cache);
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

    public function test_a_source_that_cannot_be_offered_is_failed_not_missing(): void
    {
        $this->app->bind('broken-personal-data-source', static fn (): never => throw new RuntimeException('down'));
        $this->registry->register('broken-personal-data-source', 'forum');

        $this->assertSame(PersonalDataReadOutcome::Failed, $this->reader->exportFrom('forum.posts', PersonalDataSubject::forAccount(self::USER_ID))->outcome);
    }

    public function test_it_erases_every_source_with_the_account_last(): void
    {
        $order = [];
        $remember = static function (string $key) use (&$order): \Closure {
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

    private function register(FakePersonalDataSource $source, ?string $module = null): void
    {
        $id = 'personal-data-source-'.++$this->bindings;
        // A shared instance, so the test can look at what it was asked
        $this->app->instance($id, $source);
        $this->registry->register($id, $module);
    }
}
