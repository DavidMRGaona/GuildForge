<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * Writing down a failed mail when the transactions it was sent in are undone (core#1130), with real ones:
 * the transaction that usually wraps a test would hide what happens when the outermost one ends.
 */
final class FailedMailsAfterRollbackTest extends TestCase
{
    use RefreshDatabase;

    private const string RECIPIENT = 'undone@example.com';

    /** @var list<string|null> */
    protected array $connectionsToTransact = [];

    protected function setUp(): void
    {
        // Before the application boots: with no wrapping transaction, booting it on SQLite would
        // leave the in-memory database marked as migrated for the next test classes
        $connection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '');
        if ($connection !== 'pgsql') {
            $this->markTestSkipped('Rows committed for real need PostgreSQL');
        }

        parent::setUp();
        // The one of the tests takes the first level for its own wrapping transaction, and there is none here
        $transactions = new DatabaseTransactionsManager;
        $this->app->instance('db.transactions', $transactions);
        DB::connection()->setTransactionManager($transactions);

        config(['mail.default' => 'down', 'mail.mailers.down' => ['transport' => 'down']]);
        Mail::extend('down', static fn (): AbstractTransport => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('Busy');
            }

            public function __toString(): string
            {
                return 'down';
            }
        });
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            EmailLogModel::query()->where('recipient', self::RECIPIENT)->delete();
        }

        parent::tearDown();
    }

    public function test_what_waited_for_the_undone_transaction_never_runs(): void
    {
        $ran = false;

        $this->undone('Busy', function () use (&$ran): void {
            DB::afterCommit(static function () use (&$ran): void {
                $ran = true;
            });
            $this->send();
        });

        $this->assertFalse($ran);
        $this->assertSame(1, $this->written());
    }

    public function test_it_is_kept_when_every_nested_transaction_is_undone(): void
    {
        $this->undone('Busy', fn () => DB::transaction($this->send(...)));

        $this->assertSame(1, $this->written());
    }

    public function test_it_is_kept_when_only_the_inner_transaction_is_undone(): void
    {
        DB::transaction(function (): void {
            $this->undone('Busy', $this->send(...));
        });

        $this->assertSame(1, $this->written());
    }

    public function test_it_is_kept_when_the_inner_one_ends_well_and_the_outer_one_is_undone(): void
    {
        $this->undone('Something else', function (): never {
            DB::transaction(fn () => rescue($this->send(...), report: false));

            throw new RuntimeException('Something else');
        });

        $this->assertSame(1, $this->written());
    }

    /** The transaction is undone by that failure, which goes on to whoever opened it */
    private function undone(string $failure, callable $work): void
    {
        try {
            DB::transaction(static fn () => $work());
            $this->fail('The failure was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertSame($failure, $exception->getMessage());
        }
    }

    private function send(): void
    {
        Mail::raw('Text', static fn (Message $message): Message => $message->to(self::RECIPIENT)->subject('Subject'));
    }

    private function written(): int
    {
        return EmailLogModel::query()->where('recipient', self::RECIPIENT)->count();
    }
}
