<?php

declare(strict_types=1);

namespace Tests\Support\Legal;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\Modules\Services\EnabledModulesResolverInterface;
use App\Application\Modules\Services\ModuleManagerServiceInterface;
use App\Modules\ModuleLoader;
use Illuminate\Support\Facades\File;

/**
 * A real module on disk (`book-club`, which the core has no reserve for) whose versions say different things
 * in the privacy policy. Each version has a namespace and files of its own, since PHP loads neither a class
 * nor a file twice, and `startAgain()` stands for the next PHP process: it loads what is on disk and in the database now.
 */
trait WritesPolicyModules
{
    private string $modulesPath;

    private function useModulesFolder(): void
    {
        $this->modulesPath = sys_get_temp_dir().'/gf-policy-modules-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($this->modulesPath);
        config(['modules.path' => $this->modulesPath]);
    }

    /**
     * @param  string|null  $text  what the use of the module says, null for a module without pieces
     * @param  string  $declares  more code of its provider
     * @param  string|null  $pieces  the body of the class with the pieces, instead of the one with `$text`
     */
    private function writeModule(string $version, ?string $text = 'Las lecturas que apunta.', string $declares = '', ?string $pieces = null, bool $migration = true, string $core = '>=2.0'): void
    {
        $folder = $this->modulesPath.'/book-club';
        $id = 'V'.bin2hex(random_bytes(6));
        $namespace = 'Modules\\BookClub'.$id;
        File::deleteDirectory($folder);
        File::ensureDirectoryExists($folder.'/src');
        File::put($folder.'/module.json', json_encode([
            'name' => 'book-club',
            'displayName' => 'Club de lectura',
            'version' => $version,
            'storesUtc' => true,
            'namespace' => $namespace,
            'provider' => 'BookClubServiceProvider'.$id,
            'requires' => ['core' => $core],
        ], JSON_THROW_ON_ERROR));

        if ($migration) {
            File::ensureDirectoryExists($folder.'/database/migrations');
            File::put($folder.'/database/migrations/2026_01_01_000001_create_bookclub_readers.php', <<<'MIGRATION'
                <?php

                use Illuminate\Database\Migrations\Migration;
                use Illuminate\Database\Schema\Blueprint;
                use Illuminate\Support\Facades\Schema;

                return new class extends Migration
                {
                    public function up(): void
                    {
                        Schema::create('bookclub_readers', function (Blueprint $table): void {
                            $table->id();
                            $table->string('email');
                        });
                    }

                    public function down(): void
                    {
                        Schema::dropIfExists('bookclub_readers');
                    }
                };
                MIGRATION);
        }

        if ($text !== null || $pieces !== null) {
            $declares .= ' public function registerPrivacyPolicyPieces(): array { return [BookClubPieces'.$id.'::class]; }';
            $pieces ??= self::uses((string) $text);
            File::put($folder.'/src/BookClubPieces'.$id.'.php', <<<PHP
                <?php

                namespace {$namespace};

                class BookClubPieces{$id} extends \\App\\Application\\Legal\\Contracts\\AbstractPrivacyPolicyPieces
                {
                    {$pieces}
                }
                PHP);
        }

        File::put($folder.'/src/BookClubServiceProvider'.$id.'.php', <<<PHP
            <?php

            namespace {$namespace};

            class BookClubServiceProvider{$id} extends \\App\\Modules\\ModuleServiceProvider
            {
                public function moduleName(): string { return 'book-club'; }

                {$declares}
            }
            PHP);
    }

    private static function uses(string $text): string
    {
        $text = var_export($text, true);

        return <<<PHP
            public function uses(): array
            {
                return [new \\App\\Application\\Legal\\DTOs\\PolicyUseDTO(
                    key: 'book-club.readings',
                    title: 'Club de lectura',
                    data: {$text},
                    legalBasis: 'Ejecución del servicio que usted solicita (art. 6.1.b RGPD).',
                    legalBases: [\\App\\Domain\\PersonalData\\PersonalDataLegalBasis::Contract],
                    mandatory: 'No.',
                    retention: 'La indicada en el apartado {{apartado_plazos}}.',
                )];
            }
            PHP;
    }

    private function startAgain(): void
    {
        foreach ([ModuleLoader::class, PrivacyPolicyPiecesRegistryInterface::class, ModuleManagerServiceInterface::class] as $singleton) {
            $this->app->forgetInstance($singleton);
        }

        $this->app->forgetScopedInstances();
        $this->app->make(EnabledModulesResolverInterface::class)->reset();
        $this->app->make(ModuleLoader::class)->boot();
    }

    private function manager(): ModuleManagerServiceInterface
    {
        return $this->app->make(ModuleManagerServiceInterface::class);
    }

    private function assembly(): PolicyAssemblyDTO
    {
        $this->startAgain();

        return $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();
    }
}
