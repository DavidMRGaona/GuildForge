<?php

declare(strict_types=1);

namespace Tests\Support\Modules;

use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use Illuminate\Support\Facades\File;

/**
 * Writes a module on disk with what its provider declares, and installs it without booting it. Each
 * module gets a namespace of its own: provider classes cannot be unloaded between tests. Call
 * deleteWrittenModules() in tearDown().
 */
trait WritesModuleFiles
{
    private ?string $writtenModulesPath = null;

    /** @var array<string, string> */
    private array $writtenNamespaces = [];

    /**
     * @param  string  $declares  Methods of its provider, in PHP
     * @param  array<string, string>  $messages  Its `lang/es/messages.php`
     * @param  bool  $installed  Whether it was ever turned on; false is how discovering it leaves it
     * @param  string|null  $table  A table its only migration creates, not run
     */
    private function installModuleOnDisk(string $name, string $declares, bool $enabled = false, array $messages = [], string $core = '>=2.0', bool $installed = true, ?string $table = null): ModuleModel
    {
        if ($this->writtenModulesPath === null) {
            $this->writtenModulesPath = sys_get_temp_dir().'/gf-written-'.bin2hex(random_bytes(8));
            config(['modules.path' => $this->writtenModulesPath]);
        }

        // One written again in the same test is the same module: PHP loads its file once
        $namespace = $this->writtenNamespaces[$name] ??= 'Modules\\Written'.str_replace('.', '', uniqid('S', true));
        $folder = $this->writtenModulesPath.'/'.$name;
        File::ensureDirectoryExists($folder.'/src');
        File::put($folder.'/module.json', json_encode([
            'name' => $name,
            'version' => '99.0.0', // above whatever this core asks of the module
            'storesUtc' => true,
            'namespace' => $namespace,
            'provider' => 'WrittenServiceProvider',
            'requires' => ['core' => $core],
        ], JSON_THROW_ON_ERROR));
        File::put($folder.'/src/WrittenServiceProvider.php', <<<PHP
            <?php

            namespace {$namespace};

            class WrittenServiceProvider extends \\App\\Modules\\ModuleServiceProvider
            {
                public function moduleName(): string { return '{$name}'; }

                public function register(): void { throw new \\LogicException('It must not be started to be asked'); }

                {$declares}
            }
            PHP);

        if ($messages !== []) {
            File::ensureDirectoryExists($folder.'/lang/es');
            File::put($folder.'/lang/es/messages.php', '<?php return '.var_export($messages, true).';');
        }

        if ($table !== null) {
            File::ensureDirectoryExists($folder.'/database/migrations');
            File::put($folder.'/database/migrations/2026_01_01_000001_create_'.$table.'.php', <<<PHP
                <?php

                use Illuminate\\Database\\Migrations\\Migration;
                use Illuminate\\Database\\Schema\\Blueprint;
                use Illuminate\\Support\\Facades\\Schema;

                return new class extends Migration
                {
                    public function up(): void
                    {
                        Schema::create('{$table}', fn (Blueprint \$table) => \$table->uuid('id')->primary());
                    }

                    public function down(): void
                    {
                        Schema::dropIfExists('{$table}');
                    }
                };
                PHP);
        }

        $factory = $enabled ? ModuleModel::factory()->enabled() : ModuleModel::factory()->disabled();

        return $factory->create([
            'name' => $name,
            'display_name' => ucfirst($name),
            'path' => $folder,
            'namespace' => $namespace,
            'provider' => 'WrittenServiceProvider',
            'installed_at' => $installed ? now() : null,
        ]);
    }

    private function deleteWrittenFolder(string $folder): void
    {
        File::deleteDirectory($this->writtenModulesPath.'/'.$folder);
    }

    /**
     * Its table can be created and not deleted any more.
     */
    private function breakWrittenMigration(string $module): void
    {
        foreach (File::glob($this->writtenModulesPath.'/'.$module.'/database/migrations/*.php') as $file) {
            File::put($file, str_replace('Schema::dropIfExists(', 'throw new RuntimeException(', File::get($file)));
        }
    }

    private function deleteWrittenModules(): void
    {
        if ($this->writtenModulesPath !== null) {
            File::deleteDirectory($this->writtenModulesPath);
        }
    }
}
