<?php

declare(strict_types=1);

namespace Tests\Support\PersonalData;

use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Modules\ModuleLoader;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * For a module that keeps nothing about people (core#1083). In a ModuleTestCase with `$moduleName`
 * and `$autoEnableModule = true`:
 *
 *     $this->assertModuleKeepsNoPersonalData('my-module', [
 *         'mymodule_links.name' => 'The text of a link, never a person',
 *     ]);
 *
 * It checks what the module says and the tables its migrations create: a foreign key to `users`, or
 * a column whose name points at a person, fails unless it is listed with the reason why it holds
 * nothing about anybody. A table the module only extends is listed whole, by its name. Settings and
 * JSON columns cannot be seen this way: review them by hand.
 */
trait AssertsNoPersonalData
{
    /** Column names that point at a person */
    private const string PERSONAL_COLUMN = '/^(name|surname|nickname|handle|signature|bio|ip|dni|nif|notes?|comments?|message)$'
        .'|_by(_id)?$'
        .'|(^|_)(user|account|member|person|people|author|owner|actor|creator|guest|participant|recipient|contact|player|sender|organi[sz]er|director|attendee|reporter|assignee)(_(id|ids|uuid|name))?$'
        .'|(first|last|full|display|public)_name$'
        .'|e?mail|phone|mobile|(^|_)address|birth|ip_address|user_agent/i';

    /**
     * @param  array<string, string>  $exceptions  `table.column` (or a table the module extends, or
     *                                             one it no longer has) => why it holds nothing about anybody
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
     * @return list<string> `table.column`, or a table that cannot be checked column by column
     */
    private function whatMayHoldPersonalData(string $module): array
    {
        $folder = rtrim((string) config('modules.path', base_path('modules')), '/')."/{$module}/database/migrations";
        $code = '';

        foreach (is_dir($folder) ? File::allFiles($folder) : [] as $file) {
            $code .= php_strip_whitespace($file->getPathname())."\n";
        }

        $created = $this->tablesNamedIn($code, 'create');
        $suspects = array_values(array_diff($this->tablesNamedIn($code, 'table'), $created));

        foreach ($created as $table) {
            if (! Schema::hasTable($table)) {
                // Not migrated here, renamed or dropped since: nothing was checked
                $suspects[] = $table;

                continue;
            }

            $toUsers = [];
            foreach (Schema::getForeignKeys($table) as $key) {
                if ($key['foreign_table'] === 'users') {
                    $toUsers = [...$toUsers, ...$key['columns']];
                }
            }

            foreach (Schema::getColumnListing($table) as $column) {
                if (in_array($column, $toUsers, true) || preg_match(self::PERSONAL_COLUMN, $column) === 1) {
                    $suspects[] = $table.'.'.$column;
                }
            }
        }

        return array_values(array_unique($suspects));
    }

    /**
     * @return list<string>
     */
    private function tablesNamedIn(string $code, string $method): array
    {
        $calls = preg_match_all('/(?:Schema::|->)'.$method.'\s*\(/', $code);
        $named = preg_match_all('/(?:Schema::|->)'.$method.'\s*\(\s*([\'"])([A-Za-z0-9_.]+)\1/', $code, $matches);

        $this->assertSame($calls, $named, "Name the table with a literal string in every Schema::{$method}() of the module's migrations, so its columns can be checked.");

        return array_values(array_unique($matches[2]));
    }
}
