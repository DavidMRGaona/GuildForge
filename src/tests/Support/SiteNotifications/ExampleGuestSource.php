<?php

declare(strict_types=1);

namespace Tests\Support\SiteNotifications;

use App\Application\SiteNotifications\Contracts\NamedPeopleSourceInterface;
use App\Application\SiteNotifications\Services\NamedPeopleSourceRegistryInterface;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The guests of a module that does not exist, in a table of their own, for the tests of the core.
 */
final class ExampleGuestSource implements NamedPeopleSourceInterface
{
    public const string MODULE = 'example';

    public const string TYPE = self::MODULE.'.guest';

    public const string TABLE = 'example_guests';

    /** What a guest may hang from: deleting it takes them along */
    public const string PARENTS = 'example_tables';

    /** @var (Closure(list<string>): mixed)|null what it answers instead */
    public static ?Closure $answer = null;

    /** @var list<list<string>> */
    public static array $asked = [];

    /** Creates its table and registers it; call down() at the end where nothing is rolled back */
    public static function up(): void
    {
        self::$answer = null;
        self::$asked = [];
        Schema::create(self::PARENTS, static function (Blueprint $table): void {
            $table->uuid('id')->primary();
        });
        Schema::create(self::TABLE, static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('table_id')->nullable()->constrained(self::PARENTS)->cascadeOnDelete();
            $table->string('name');
            $table->timestamp('anonymized_at')->nullable();
        });
        app(NamedPeopleSourceRegistryInterface::class)->registerMany([self::class], self::MODULE);
    }

    public static function down(): void
    {
        Schema::dropIfExists(self::TABLE);
        Schema::dropIfExists(self::PARENTS);
    }

    public static function guest(?string $tableId = null): PersonReference
    {
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert(['id' => $id, 'name' => 'Ana', 'table_id' => $tableId]);

        return PersonReference::of(self::TYPE, $id);
    }

    /** What the erasure of a module does to its row, before it forgets the notices */
    public static function anonymize(PersonReference $guest): void
    {
        DB::table(self::TABLE)->where('id', $guest->id())->update(['name' => 'Invitado/a', 'anonymized_at' => now()]);
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function table(): string
    {
        return self::TABLE;
    }

    public function stillSomebody(array $ids): array
    {
        self::$asked[] = $ids;

        if (self::$answer instanceof Closure) {
            return (self::$answer)($ids);
        }

        /** @var list<string> $somebody */
        $somebody = DB::table(self::TABLE)->whereIn('id', $ids)->whereNull('anonymized_at')->pluck('id')->all();

        return $somebody;
    }
}
