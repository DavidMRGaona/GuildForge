<?php

declare(strict_types=1);

namespace Tests\Integration\Infrastructure\Legal;

use App\Application\Legal\Services\KeptPolicyPiecesInterface;
use App\Infrastructure\Legal\Pieces\PiecesBuilder;
use App\Infrastructure\Legal\Reserves\ContactsReserve;
use App\Infrastructure\Legal\Reserves\PolicyReserves;
use App\Infrastructure\Persistence\Eloquent\Models\KeptPolicyPiecesModel;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The copies of what the modules said in the privacy policy (core#1288): what comes out is what went in, and
 * a copy that is not what a module could have said is never used.
 */
final class KeptPolicyPiecesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_what_every_module_says_comes_back_as_it_was(): void
    {
        $builder = new PiecesBuilder($this->app);
        $expected = [];

        foreach (PolicyReserves::modules() as $module) {
            $class = PolicyReserves::classFor($module);
            $this->assertNotNull($class);
            $expected[$module] = $builder->build($module, [$class]);
            $this->kept()->keep($expected[$module], '1.2.3');
        }

        $read = $this->kept()->read(PolicyReserves::modules());

        $this->assertSame([], $read->unreadable);

        foreach ($expected as $module => $pieces) {
            $this->assertEquals($pieces, $read->texts[$module]->pieces, $module);
            $this->assertSame('1.2.3', $read->texts[$module]->version);
        }
    }

    public function test_only_what_is_asked_for_is_read_and_what_was_never_kept_is_not_a_failure(): void
    {
        $this->keepContacts();

        $this->assertSame([], $this->kept()->read([])->texts);
        $read = $this->kept()->read(['forum']);
        $this->assertSame([], $read->texts);
        $this->assertSame([], $read->unreadable);
    }

    public function test_the_same_text_is_not_written_again_and_a_new_version_is(): void
    {
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->assertTrue($this->keepContacts());
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->assertFalse($this->keepContacts());
        $this->assertSame('2026-12-01', KeptPolicyPiecesModel::query()->sole()->kept_at->format('Y-m-d'));

        $this->assertTrue($this->keepContacts('1.0.1'));
        $this->assertSame('2026-12-02', KeptPolicyPiecesModel::query()->sole()->kept_at->format('Y-m-d'));
    }

    /**
     * @return iterable<string, array{Closure(array<string, mixed>): mixed}>
     */
    public static function whatNoModuleCouldHaveSaid(): iterable
    {
        yield 'a script' => [static fn (array $data): array => self::with($data, 'uses', 'data', 'Sus datos<script>alert(1)</script>.')];
        yield 'an attribute' => [static fn (array $data): array => self::with($data, 'uses', 'data', '<strong onclick="alert(1)">Sus datos</strong>.')];
        yield 'a link that runs code' => [static fn (array $data): array => self::with($data, 'uses', 'data', '<a href="javascript:alert(1)">Sus datos</a>.')];
        yield 'markup in a title' => [static fn (array $data): array => self::with($data, 'uses', 'title', '<img src=x>')];
        yield 'a use of another module' => [static fn (array $data): array => self::with($data, 'uses', 'key', 'forum.posts')];
        yield 'a legal basis nobody knows' => [static fn (array $data): array => self::with($data, 'uses', 'legalBases', ['whim'])];
        yield 'an order that is not a number' => [static fn (array $data): array => self::with($data, 'uses', 'order', '1')];
        yield 'a slot nobody knows' => [static fn (array $data): array => [...$data, 'listItems' => [['slot' => 'nowhere', 'text' => 'cosas', 'order' => 100]]]];
        yield 'a retention line without its label' => [static fn (array $data): array => [...$data, 'retention' => [['text' => 'Sin etiqueta.', 'order' => 100]]]];
        yield 'a field missing' => [static function (array $data): array {
            unset($data['uses'][0]['mandatory']);

            return $data;
        }];
        yield 'a section missing' => [static function (array $data): array {
            unset($data['recipients']);

            return $data;
        }];
        yield 'a section that is not a list' => [static fn (array $data): array => [...$data, 'uses' => ['a' => $data['uses'][0]]]];
        yield 'too much' => [static fn (array $data): array => [...$data, 'leaving' => array_fill(0, 13, ['text' => 'Se borra.', 'order' => 100])]];
        yield 'nothing at all' => [static fn (array $data): array => [...array_map(static fn (): array => [], $data), 'format' => $data['format']]];
        yield 'a format of a later core' => [static fn (array $data): array => [...$data, 'format' => 99]];
        yield 'not even an object' => [static fn (): string => 'text'];
    }

    /**
     * @param  Closure(array<string, mixed>): mixed  $tamper
     */
    #[DataProvider('whatNoModuleCouldHaveSaid')]
    public function test_a_copy_that_is_not_what_a_module_could_have_said_is_never_used(Closure $tamper): void
    {
        $this->keepContacts();
        $row = KeptPolicyPiecesModel::query()->sole();
        /** @var array<string, mixed> $data */
        $data = json_decode($row->pieces, true, flags: JSON_THROW_ON_ERROR);
        $row->update(['pieces' => json_encode($tamper($data), JSON_THROW_ON_ERROR)]);

        $this->assertUnreadable();
    }

    #[TestWith([''])]
    #[TestWith(['latest'])]
    #[TestWith(['<b>1.0.0</b>'])]
    public function test_a_copy_that_does_not_say_which_version_said_it_is_never_used(string $version): void
    {
        $this->keepContacts();
        KeptPolicyPiecesModel::query()->sole()->update(['version' => $version]);

        $this->assertUnreadable();
    }

    public function test_a_copy_that_says_wrong_which_version_ran_last_is_never_used(): void
    {
        $this->keepContacts();
        KeptPolicyPiecesModel::query()->sole()->update(['ran_version' => 'latest']);

        $this->assertUnreadable();
    }

    public function test_noting_the_version_that_ran_changes_nothing_else_and_makes_no_copy(): void
    {
        $this->kept()->noteThatRan('contacts', '1.0.0');
        $this->assertDatabaseEmpty('kept_policy_pieces');

        $this->keepContacts();
        $before = $this->kept()->read(['contacts'])->texts['contacts'];
        $this->assertSame('1.0.0', $before->ranVersion);

        $this->kept()->noteThatRan('contacts', '2.0.0');
        $after = $this->kept()->read(['contacts'])->texts['contacts'];
        $this->assertSame('2.0.0', $after->ranVersion);
        $this->assertSame('1.0.0', $after->version);
        $this->assertEquals($before->pieces, $after->pieces);
    }

    public function test_a_copy_that_is_not_json_is_never_used(): void
    {
        $this->keepContacts();
        KeptPolicyPiecesModel::query()->sole()->update(['pieces' => '{"format":1,']);

        $this->assertUnreadable();
    }

    public function test_a_copy_that_cannot_be_used_is_replaced_by_the_next_good_one(): void
    {
        $this->keepContacts();
        KeptPolicyPiecesModel::query()->sole()->update(['pieces' => 'broken']);

        $this->assertTrue($this->keepContacts());
        $this->assertSame([], $this->kept()->read(['contacts'])->unreadable);
    }

    public function test_copies_that_cannot_be_read_are_never_taken_for_none(): void
    {
        Schema::drop('kept_policy_pieces');

        $read = $this->kept()->read(['contacts', 'forum']);

        $this->assertSame([], $read->texts);
        $this->assertSame(['contacts', 'forum'], $read->unreadable);
        $this->expectException(QueryException::class);
        $this->kept()->assertAvailable();
    }

    public function test_what_is_logged_names_the_module_and_the_reason_and_never_the_text(): void
    {
        $this->keepContacts();
        KeptPolicyPiecesModel::query()->sole()->update(['pieces' => '{"secret":"text"}']);
        $log = Log::spy();

        $this->kept()->read(['contacts']);

        $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context['module'] === 'contacts'
            && ! str_contains($message.json_encode($context, JSON_THROW_ON_ERROR), 'secret'));
    }

    public function test_a_text_is_forgotten(): void
    {
        $this->keepContacts();

        $this->assertTrue($this->kept()->forget('contacts'));
        $this->assertFalse($this->kept()->forget('contacts'));
        $this->assertDatabaseEmpty('kept_policy_pieces');
    }

    private function assertUnreadable(): void
    {
        $read = $this->kept()->read(['contacts']);

        $this->assertSame([], $read->texts);
        $this->assertSame(['contacts'], $read->unreadable);
    }

    private function keepContacts(string $version = '1.0.0'): bool
    {
        return $this->kept()->keep((new PiecesBuilder($this->app))->build('contacts', [ContactsReserve::class]), $version);
    }

    private function kept(): KeptPolicyPiecesInterface
    {
        return $this->app->make(KeptPolicyPiecesInterface::class);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function with(array $data, string $section, string $field, mixed $value): array
    {
        self::assertIsArray($data[$section]);
        self::assertIsArray($data[$section][0]);
        self::assertArrayHasKey($field, $data[$section][0]);
        $data[$section][0][$field] = $value;

        return $data;
    }
}
