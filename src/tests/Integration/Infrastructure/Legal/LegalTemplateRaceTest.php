<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Legal;

use App\Application\Legal\DTOs\LegalTemplateApplicationDTO;
use App\Application\Legal\Services\LegalTemplatesInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Search\Services\SearchIndexerInterface;
use App\Domain\Legal\Exceptions\LegalTextChangedMeanwhileException;
use App\Infrastructure\Legal\Templates\LegalTemplateCatalog;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

/**
 * Two people applying a template at once, on two real connections (PostgreSQL only: SQLite has no row locks). The second
 * waits for the rows the first holds (it gives up after a short timeout, which proves it), and once the first committed
 * it finds that the page changed.
 *
 * The rows are committed (no wrapping transaction, so the second connection sees them) and deleted at the end.
 */
final class LegalTemplateRaceTest extends TestCase
{
    use RefreshDatabase;

    private const string SECOND = 'legal_template_race';

    private const string PAGE = 'terminos-y-condiciones';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    /** @var list<string> */
    private array $keysBefore = [];

    protected function setUp(): void
    {
        // Before the application boots: with no wrapping transaction, booting it on SQLite would leave the in-memory
        // database marked as migrated for the next test classes
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '');
        if ($connection !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        parent::setUp();

        // Nothing of the search is left behind
        $this->app->instance(SearchIndexerInterface::class, Mockery::mock(SearchIndexerInterface::class)->shouldIgnoreMissing());
        $this->keysBefore = array_values(SettingModel::query()->pluck('key')->map(static fn (mixed $key): string => (string) $key)->all());
        config(['database.connections.'.self::SECOND => config('database.connections.'.config('database.default'))]);
        SettingModel::query()->updateOrCreate(['key' => 'legal_terms_content'], ['value' => '<p>Nuestras condiciones</p>']);
        SettingModel::query()->updateOrCreate(['key' => 'legal_terms_published'], ['value' => '1']);
        // Every row a save locks is there already: the second person can only wait for the lock, never for a row the first
        // is creating
        DB::transaction(fn (): array => $this->app->make(LegalTextStoreInterface::class)->readForSave());
    }

    protected function tearDown(): void
    {
        if ($this->app === null) {
            parent::tearDown();

            return;
        }

        DB::setDefaultConnection((string) config('database.default'));

        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        LegalPageVersionModel::query()->delete();
        SettingModel::query()->whereNotIn('key', $this->keysBefore)->delete();
        DB::purge(self::SECOND);

        parent::tearDown();
    }

    public function test_the_second_person_waits_and_then_finds_that_the_page_changed(): void
    {
        $seen = $this->app->make(LegalTextStoreInterface::class)->read()[self::PAGE]->fingerprint();
        $apply = fn (): LegalTemplateApplicationDTO => $this->app->make(LegalTemplatesInterface::class)->apply(self::PAGE, LegalTemplateCatalog::version(self::PAGE), $seen, true, null);

        // The first has read the page and written nothing yet: only the lock keeps the second from reading the same
        DB::beginTransaction();
        $this->app->make(LegalTextStoreInterface::class)->readForSave();

        try {
            $this->onTheSecondConnection($apply);
            $this->fail('The second person did not wait for the first');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
        }

        $this->assertNull($apply()->refusal);
        DB::commit();

        try {
            $this->onTheSecondConnection($apply);
            $this->fail('The second person applied over what the first had written');
        } catch (LegalTextChangedMeanwhileException) {
            $this->assertSame(['before_history', 'template_applied'], LegalPageVersionModel::query()->where('page', self::PAGE)->orderBy('created_at')->orderBy('id')->pluck('reason')->all());
        }
    }

    /**
     * Runs on the second connection, which gives up waiting for a lock after a short while.
     *
     * @param  callable(): LegalTemplateApplicationDTO  $call
     */
    private function onTheSecondConnection(callable $call): void
    {
        $default = (string) config('database.default');
        DB::connection(self::SECOND)->statement("SET lock_timeout = '300ms'");
        DB::setDefaultConnection(self::SECOND);

        try {
            $call();
        } finally {
            DB::setDefaultConnection($default);
        }
    }
}
