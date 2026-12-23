<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Proposals;

use App\Application\Proposals\DTOs\ArticleProposalDataDTO;
use App\Application\Proposals\DTOs\EventProposalDataDTO;
use App\Application\Proposals\DTOs\ProposalEligibilityDTO;
use App\Application\Proposals\DTOs\ProposalSettingsDTO;
use App\Application\Proposals\DTOs\ProposalTypeSettingsDTO;
use App\Application\Proposals\Services\ProposalServiceInterface;
use App\Application\Proposals\Services\ProposalSettingsServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\Proposals\Enums\ProposalStatus;
use App\Domain\Proposals\Enums\ProposalType;
use App\Domain\Proposals\Exceptions\ProposalNotAllowedException;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use ArrayObject;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A proposal reviewed while the proposals of its author, or the old rejected ones, are being
 * deleted (core#1197), on two real connections (PostgreSQL only: SQLite has no row locks). What was
 * approved meanwhile is never deleted.
 *
 * The rows are committed, so the second connection sees them: the database is migrated again for
 * whatever test comes next.
 */
final class ProposalErasureRaceTest extends TestCase
{
    use RefreshDatabase;

    private const string SECOND = 'proposal_erasure_race';

    /** @var list<string> */
    protected array $connectionsToTransact = [];

    private string $first;

    private UserModel $proposer;

    private UserModel $reviewer;

    protected function setUp(): void
    {
        // Before the application boots: with no wrapping transaction, booting it on SQLite would
        // leave the in-memory database marked as migrated for the next test classes
        if ((getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '')) !== 'pgsql') {
            $this->markTestSkipped('Row locks need PostgreSQL');
        }

        parent::setUp();

        Notification::fake();
        $this->first = DB::getDefaultConnection();
        config(['database.connections.'.self::SECOND => config('database.connections.'.$this->first)]);
        $this->proposer = UserModel::factory()->create();
        $this->reviewer = UserModel::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        if ($this->app === null) {
            parent::tearDown();

            return;
        }

        DB::setDefaultConnection($this->first);

        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        DB::purge(self::SECOND);
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    /**
     * @return array<string, array{ProposalType}>
     */
    public static function types(): array
    {
        return ['event' => [ProposalType::Event], 'article' => [ProposalType::Article]];
    }

    #[DataProvider('types')]
    public function test_a_proposal_approved_once_it_was_listed_is_not_deleted(ProposalType $type): void
    {
        $approved = $this->proposal($type, ProposalStatus::PendingReview);
        $draft = $this->proposal($type, ProposalStatus::Draft);
        $this->onceRead($type->value, fn () => $this->app->make(ProposalServiceInterface::class)->approve($this->reviewer->id, $type, $approved));

        $deleted = $this->app->make(ProposalServiceInterface::class)->deleteUnpublishedOf($this->proposer->id);

        $this->assertSame(1, $deleted);
        $this->assertSame(ProposalStatus::Approved, $this->statusOf($type, $approved));
        $this->assertNull($this->statusOf($type, $draft));
    }

    public function test_a_proposal_deleted_by_somebody_else_once_it_was_listed_is_passed_over(): void
    {
        $gone = $this->proposal(ProposalType::Event, ProposalStatus::Draft);
        $this->proposal(ProposalType::Event, ProposalStatus::Draft);
        $this->onceRead(ProposalType::Event->value, fn () => $this->app->make(ProposalServiceInterface::class)->delete($this->proposer->id, ProposalType::Event, $gone));

        $this->assertSame(1, $this->app->make(ProposalServiceInterface::class)->deleteUnpublishedOf($this->proposer->id));
    }

    #[DataProvider('types')]
    public function test_an_old_rejected_proposal_that_is_no_longer_rejected_is_not_purged(ProposalType $type): void
    {
        $this->app->make(ProposalSettingsServiceInterface::class)->save(new ProposalSettingsDTO(rejectedRetentionDays: 30));
        $reopened = $this->proposal($type, ProposalStatus::Rejected, ['reviewed_at' => now()->subDays(31)]);
        $old = $this->proposal($type, ProposalStatus::Rejected, ['reviewed_at' => now()->subDays(31)]);
        $this->onceRead($type->value, fn () => DB::table($type->value)->where('id', $reopened)->update(['proposal_status' => ProposalStatus::Approved->value]));

        $this->assertSame(1, $this->app->make(ProposalServiceInterface::class)->purgeRejected());

        $this->assertSame(ProposalStatus::Approved, $this->statusOf($type, $reopened));
        $this->assertNull($this->statusOf($type, $old));
    }

    #[DataProvider('types')]
    public function test_the_purge_of_an_anonymized_account_keeps_a_proposal_approved_once_it_was_listed(ProposalType $type): void
    {
        $approved = $this->proposal($type, ProposalStatus::PendingReview);
        $draft = $this->proposal($type, ProposalStatus::Draft);
        DB::table('users')->where('id', $this->proposer->id)->update(['anonymized_at' => now()]);
        $this->onceRead($type->value, fn () => DB::table($type->value)->where('id', $approved)->update(['proposal_status' => ProposalStatus::Approved->value]), 'select "id" from "'.$type->value.'"');

        $this->assertSame(1, $this->app->make(ProposalServiceInterface::class)->purgeOfAnonymizedAccounts());

        $this->assertSame(ProposalStatus::Approved, $this->statusOf($type, $approved));
        $this->assertNull($this->statusOf($type, $draft));
    }

    public function test_the_purge_takes_the_account_before_the_proposal(): void
    {
        $id = $this->proposal(ProposalType::Event, ProposalStatus::Draft);
        DB::table('users')->where('id', $this->proposer->id)->update(['anonymized_at' => now()]);
        $purge = fn () => $this->app->make(ProposalServiceInterface::class)->purgeOfAnonymizedAccounts();
        // Both are held: it stops at the first one it asks for
        DB::beginTransaction();
        DB::table('events')->where('id', $id)->lockForUpdate()->get();
        DB::table('users')->where('id', $this->proposer->id)->lockForUpdate()->get();

        try {
            $this->onSecond($purge);
            $this->fail('It did not wait');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
            $this->assertStringContainsString('from "users"', $exception->getSql());
        }

        DB::rollBack();
        $this->assertSame(1, $this->onSecond($purge));
    }

    /**
     * The same order as the anonymization, the account first: an approval that held the proposal
     * while a module asks for the account would block it for good, and be blocked by it.
     */
    public function test_an_approval_waits_for_the_anonymization_before_holding_the_proposal(): void
    {
        $id = $this->proposal(ProposalType::Event, ProposalStatus::PendingReview);
        $approve = fn () => $this->app->make(ProposalServiceInterface::class)->approve($this->reviewer->id, ProposalType::Event, $id);
        DB::beginTransaction();
        $this->app->make(UserServiceInterface::class)->anonymize($this->proposer->id);

        try {
            $this->onSecond($approve);
            $this->fail('It did not wait for the anonymization');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
            $this->assertStringContainsString('from "users"', $exception->getSql());
            $this->assertStringContainsString('for no key update', $exception->getSql());
        }

        DB::commit();
        $this->assertNull($this->statusOf(ProposalType::Event, $id));
    }

    /**
     * @return array<string, array{ProposalType, string}>
     */
    public static function typesAndWaysToGo(): array
    {
        return [
            'event, anonymized' => [ProposalType::Event, 'anonymize'],
            'article, anonymized' => [ProposalType::Article, 'anonymize'],
            'event, deactivated' => [ProposalType::Event, 'delete'],
            'article, deactivated' => [ProposalType::Article, 'delete'],
        ];
    }

    #[DataProvider('typesAndWaysToGo')]
    public function test_a_draft_is_not_saved_for_an_account_that_goes_once_it_was_allowed(ProposalType $type, string $going): void
    {
        $this->allowProposals();
        $this->onceRead('users', fn () => $going === 'anonymize'
            ? $this->app->make(UserServiceInterface::class)->anonymize($this->proposer->id)
            : UserModel::query()->findOrFail($this->proposer->id)->delete());

        try {
            $this->create($type);
            $this->fail('The account was gone');
        } catch (ProposalNotAllowedException $refused) {
            $this->assertSame(ProposalEligibilityDTO::ACCOUNT_INACTIVE, $refused->reason);
        }

        $this->assertSame(0, DB::table($type->value)->where('proposed_by', $this->proposer->id)->count());
    }

    #[DataProvider('types')]
    public function test_saving_a_draft_waits_for_the_anonymization(ProposalType $type): void
    {
        $this->allowProposals();
        DB::beginTransaction();
        $this->app->make(UserServiceInterface::class)->anonymize($this->proposer->id);

        try {
            $this->onSecond(fn () => $this->create($type));
            $this->fail('It did not wait for the anonymization');
        } catch (QueryException $exception) {
            $this->assertSame('55P03', $exception->getCode(), 'Expected a lock timeout');
            $this->assertStringContainsString('from "users"', $exception->getSql());
        }
    }

    private function allowProposals(): void
    {
        $this->app->make(ProposalSettingsServiceInterface::class)->save(new ProposalSettingsDTO(
            events: new ProposalTypeSettingsDTO(enabled: true),
            articles: new ProposalTypeSettingsDTO(enabled: true),
        ));
    }

    private function create(ProposalType $type): string
    {
        $service = $this->app->make(ProposalServiceInterface::class);

        return $type === ProposalType::Event
            ? $service->createEvent($this->proposer->id, new EventProposalDataDTO(
                title: 'Jornada',
                description: '<p>Mi teléfono es 600123456</p>',
                startDate: new DateTimeImmutable('+10 days'),
                endDate: new DateTimeImmutable('+11 days'),
            ))
            : $service->createArticle($this->proposer->id, new ArticleProposalDataDTO(title: 'Crónica', content: '<p>Mi teléfono es 600123456</p>'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function proposal(ProposalType $type, ProposalStatus $status, array $attributes = []): string
    {
        $attributes = ['proposed_by' => $this->proposer->id, ...$attributes];

        return $type === ProposalType::Event
            ? EventModel::factory()->proposal($status)->createOne($attributes)->id
            : ArticleModel::factory()->proposal($status)->createOne($attributes)->id;
    }

    private function statusOf(ProposalType $type, string $id): ?ProposalStatus
    {
        $model = $type === ProposalType::Event ? EventModel::query() : ArticleModel::query();

        return $model->includingUnsubmittedProposals()->find($id)?->proposalStatus();
    }

    /**
     * Runs something on the second connection, committed, right after the first one read a table: the
     * proposals it is about to delete, or the account it is about to save a draft for.
     *
     * @param  Closure(): mixed  $meanwhile
     */
    private function onceRead(string $table, Closure $meanwhile, string $startingWith = 'select'): void
    {
        /** @var ArrayObject<int, true> $done */
        $done = new ArrayObject;
        $this->beforeApplicationDestroyed(function () use ($done): void {
            $this->assertCount(1, $done, 'The table was never read');
        });
        $table = '"'.$table.'"';
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($done, $table, $meanwhile, $startingWith): void {
            if ($done->count() > 0 || $query->connectionName !== $this->first || ! str_starts_with($query->sql, $startingWith) || ! str_contains($query->sql, 'from '.$table)) {
                return;
            }

            $done[] = true;
            $this->onSecond($meanwhile);
        });
    }

    /**
     * @param  Closure(): mixed  $work
     */
    private function onSecond(Closure $work): mixed
    {
        DB::setDefaultConnection(self::SECOND);

        try {
            DB::statement("SET lock_timeout = '300ms'");

            return $work();
        } finally {
            DB::setDefaultConnection($this->first);
        }
    }
}
