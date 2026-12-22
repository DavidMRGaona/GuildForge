<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Modules\Services\ModulePathResolver;
use App\Modules\ModuleLoader;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * For a module that keeps nothing about people (core#1083). In a ModuleTestCase with `$moduleName`
 * and `$autoEnableModule = true`:
 *
 *     $this->assertModuleKeepsNoPersonalData('my-module', [
 *         'mymodule_links.label' => 'The text of a link, written by the site',
 *     ]);
 *
 * It checks what the module says against the tables its migrations create, and fails closed: every
 * column needs a written reason, except dates, flags and numbers that are no id and do not sound
 * like a person, the table's own `id` (its primary key, and no key to somebody else's table), and
 * foreign keys to another table of the module or to a thing of the core. Whatever cannot be read (raw SQL, renames, a table that is not there or belongs to
 * somebody else, a migration in which no table is recognised, no migrations at all) needs one too.
 *
 * It does NOT see an own `id` filled with an account's without a foreign key, the module's settings, what goes into the core's own tables or cache, files, logs,
 * nor data sent to an external service, which counts as keeping it even with no table at all. And
 * it cannot tell whether a reason is true: read them in the review.
 */
trait AssertsNoPersonalData
{
    /** Column types that hold no text and no id by themselves, on PostgreSQL and SQLite */
    private const array HARMLESS_TYPES = [
        'bool', 'boolean', 'tinyint',
        'date', 'datetime', 'time', 'timetz', 'timestamp', 'timestamptz',
        'int', 'int2', 'int4', 'int8', 'integer', 'smallint', 'bigint',
        'numeric', 'decimal', 'float', 'float4', 'float8', 'double', 'real',
    ];

    /**
     * Dates and numbers that are about a person all the same: ids, birth dates, phones, where somebody
     * is. Short words only as a whole word of the name (`age`, never `page` or `image_count`), and an
     * age only when it is somebody's, not the limits of an activity (`min_age`, `age_limit`).
     */
    private const string SUSPICIOUS_NAME = '/(^|_)(id|ids|by)$|birth|phone|mobile|telefono|dni|nif|iban|passport|latitude|longitude|post(al)?_?code'
        .'|(^|_)(ip|tel|born|dob|owner|zip|lat|lng|lon)($|_)|(^|_)(member_number|assigned_to)$|(^|_)(?<!min_|max_|minimum_|maximum_)age$/i';

    /** Core tables of things: a key to one of them points at nobody. Any other needs a reason */
    private const array CORE_THINGS = [
        'events', 'articles', 'galleries', 'photos', 'tags', 'hero_slides', 'menu_items', 'media_files', 'modules', 'roles', 'permissions',
    ];

    /**
     * @param  array<string, string>  $exceptions  what the failure names (`table.column`, a table, a
     *                                             migration's file name or `migrations`) => why it
     *                                             holds nothing about anybody
     */
    protected function assertModuleKeepsNoPersonalData(string $module, array $exceptions = []): void
    {
        $provider = $this->app->make(ModuleLoader::class)->getProvider($module);

        $this->assertNotNull($provider, "Module '{$module}' is not loaded.");
        $this->assertTrue($provider->keepsNoPersonalData(), 'Return true from keepsNoPersonalData().');
        $this->assertSame([], $provider->registerPersonalDataSources(), 'A module with sources keeps personal data.');

        $result = $this->app->make(PersonalDataReaderInterface::class)->describe();

        $this->assertNotContains($module, $result->failedSources);
        $this->assertNotContains($module, $result->undeclaredModules);

        foreach ($exceptions as $what => $reason) {
            $this->assertNotSame('', trim($reason), "Write the reason why '{$what}' holds nothing about anybody.");
        }

        $suspects = $this->whatMayHoldPersonalData($module);
        $unexplained = implode(', ', array_diff($suspects, array_keys($exceptions)));
        $stale = implode(', ', array_diff(array_keys($exceptions), $suspects));

        $this->assertSame('', $unexplained, "These may hold personal data: offer a source, or list each with its reason: {$unexplained}.");
        $this->assertSame('', $stale, "These exceptions match nothing any more, take them away: {$stale}.");
    }

    /**
     * @return list<string>
     */
    private function whatMayHoldPersonalData(string $module): array
    {
        $entity = $this->app->make(ModuleRepositoryInterface::class)->findByName(ModuleName::fromString($module));
        $this->assertInstanceOf(Module::class, $entity);

        // Where the loader finds the module, so another folder is never taken for an empty one
        $folder = $this->app->make(ModulePathResolver::class)->resolve($entity).'/database/migrations';
        $files = is_dir($folder) ? array_filter(File::allFiles($folder), static fn (\SplFileInfo $file): bool => $file->getExtension() === 'php') : [];

        if ($files === []) {
            return ['migrations'];
        }

        $suspects = [];
        $created = [];
        $extended = [];

        foreach ($files as $file) {
            $code = php_strip_whitespace($file->getPathname());
            [$creates, $allCreatesNamed] = $this->tablesNamedIn($code, 'create');
            [$changes, $allChangesNamed] = $this->tablesNamedIn($code, 'table');
            $unreadable = preg_match('/(?:::|->)(?:statement|unprepared|rename)\s*\(|\b(?:create|alter)\s+(?:\w+\s+)*table\b/i', $code) === 1;

            if ($unreadable || ! $allCreatesNamed || ! $allChangesNamed || [...$creates, ...$changes] === []) {
                $suspects[] = $file->getBasename('.php');
            }

            $created = [...$created, ...$creates];
            $extended = [...$extended, ...$changes];
        }

        $created = array_values(array_unique($created));
        $suspects = [...$suspects, ...array_diff($extended, $created)];

        foreach ($created as $table) {
            // Not migrated here, renamed or dropped since: nothing was checked
            $suspects = [...$suspects, ...(Schema::hasTable($table) ? $this->suspiciousColumns($table, $created) : [$table])];
        }

        return array_values(array_unique($suspects));
    }

    /**
     * @param  list<string>  $ownTables
     * @return list<string> `table.column`
     */
    private function suspiciousColumns(string $table, array $ownTables): array
    {
        $things = [];
        $elsewhere = [];

        foreach (Schema::getForeignKeys($table) as $key) {
            if (in_array($key['foreign_table'], [...$ownTables, ...self::CORE_THINGS], true)) {
                $things = [...$things, ...$key['columns']];
            } else {
                $elsewhere = [...$elsewhere, ...$key['columns']];
            }
        }

        $suspects = [];
        $ownId = in_array(['id'], array_column(array_filter(Schema::getIndexes($table), static fn (array $index): bool => $index['primary']), 'columns'), true);

        foreach (Schema::getColumns($table) as $column) {
            $name = $column['name'];
            $harmless = ($name === 'id' && $ownId)
                || in_array($name, $things, true)
                || (in_array(strtolower($column['type_name']), self::HARMLESS_TYPES, true) && preg_match(self::SUSPICIOUS_NAME, $name) !== 1);

            if (! $harmless || in_array($name, $elsewhere, true)) {
                $suspects[] = $table.'.'.$name;
            }
        }

        return $suspects;
    }

    /**
     * The tables a call names with a literal string, and whether every call does.
     *
     * @return array{0: list<string>, 1: bool}
     */
    private function tablesNamedIn(string $code, string $method): array
    {
        $calls = preg_match_all('/(?:Schema::|->)'.$method.'\s*\(/i', $code);
        $named = preg_match_all('/(?:Schema::|->)'.$method.'\s*\(\s*([\'"])([A-Za-z0-9_.]+)\1/i', $code, $matches);

        return [array_values(array_unique($matches[2])), $calls === $named];
    }
}
