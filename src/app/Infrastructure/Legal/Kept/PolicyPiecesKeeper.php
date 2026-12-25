<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Kept;

use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyPiecesReviewDTO;
use App\Application\Legal\Services\KeptPolicyPiecesInterface;
use App\Application\Legal\Services\PolicyPiecesKeeperInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Application\Modules\Services\ModuleCompatibilityServiceInterface;
use App\Domain\Legal\Enums\PolicyPiecesReviewOutcome;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\Modules\ValueObjects\ModuleVersion;
use App\Infrastructure\Legal\Pieces\PiecesBuilder;
use App\Infrastructure\Legal\Pieces\PiecesRefused;
use App\Infrastructure\Legal\Pieces\PrivacyPolicyPiecesReader;
use App\Infrastructure\Modules\Services\ModuleManifestReader;
use App\Infrastructure\Modules\Services\ModulePathResolver;
use App\Infrastructure\Persistence\Eloquent\Models\ModuleModel;
use App\Infrastructure\Support\DailyWarnings;
use App\Modules\ModuleLoader;
use App\Modules\ModuleServiceProvider;
use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * See PolicyPiecesKeeperInterface. Reasons for leaving a copy as it was: those of PiecesBuilder and of the
 * registry and, besides, `no_code` (its files are missing or not compatible, so none of its code runs),
 * `undeclared` (it offers no piece and does not say it keeps nothing), `changing` (its files and the database
 * say different versions: an update is halfway, or module:discover has not run since) and `failed`.
 */
final readonly class PolicyPiecesKeeper implements PolicyPiecesKeeperInterface
{
    /** Reported elsewhere, or over by itself: nothing to warn about each day */
    private const array QUIET_REASONS = ['no_code', 'changing'];

    private PiecesBuilder $builder;

    private DailyWarnings $warnings;

    public function __construct(
        private KeptPolicyPiecesInterface $kept,
        private ModuleRepositoryInterface $modules,
        private ModuleLoader $loader,
        private PrivacyPolicyPiecesRegistryInterface $registry,
        private ModuleCompatibilityServiceInterface $compatibility,
        private Application $app,
        private ModulePathResolver $paths = new ModulePathResolver,
        private ModuleManifestReader $manifests = new ModuleManifestReader,
    ) {
        $this->builder = new PiecesBuilder($app);
        $this->warnings = new DailyWarnings(KeptPolicyPieces::WARNING_PREFIX, static fn (): Cache => $app->make(Cache::class));
    }

    public function modules(): array
    {
        // Turned on once, so there may be data
        $names = array_map(static fn (Module $module): string => $module->name()->value, array_filter(
            $this->modules->all()->all(),
            $this->isInstalled(...),
        ));
        sort($names, SORT_STRING);

        return $names;
    }

    public function review(string $module): PolicyPiecesReviewDTO
    {
        try {
            $installed = $this->modules->findByName(new ModuleName($module));

            if (! $installed instanceof Module || ! $this->isInstalled($installed)) {
                return new PolicyPiecesReviewDTO(PolicyPiecesReviewOutcome::NotInstalled);
            }

            return new PolicyPiecesReviewDTO($this->settle($installed));
        } catch (Throwable $exception) {
            $reason = $exception instanceof PiecesRefused ? $exception->reason : 'failed';

            if (! in_array($reason, self::QUIET_REASONS, true) && ($reason !== 'undeclared' || $this->hadSaidSomething($module))) {
                // Never the message of an exception: a module's text may carry what a person can see
                $this->warnings->warn('keeper|'.$module.'|'.$reason, 'What a module says in the privacy policy cannot be kept, so its copy stays as it was.', [
                    'module' => $module,
                    'reason' => $reason,
                    'exception' => $exception instanceof PiecesRefused ? $exception->exception : $exception::class,
                ]);
            }

            return new PolicyPiecesReviewDTO(PolicyPiecesReviewOutcome::Refused, $reason);
        }
    }

    /**
     * Every module starts without declaring anything. One that did and no longer does most likely lost it.
     */
    private function hadSaidSomething(string $module): bool
    {
        $copies = $this->kept->read([$module]);

        return $copies->texts !== [] || $copies->unreadable !== [];
    }

    private function isInstalled(Module $module): bool
    {
        return $module->isEnabled() || $module->isInstalled();
    }

    private function settle(Module $module): PolicyPiecesReviewOutcome
    {
        $version = $module->version()->value();

        if ($this->versionOnDisk($module) !== $version) {
            throw new PiecesRefused('-', 'changing');
        }

        if (! $this->compatibility->checkInstalled($module->name())->isCompatible()) {
            throw new PiecesRefused('-', 'no_code');
        }

        // Before its code is asked, which may end the process: whatever it says, the data is this version's now
        $this->whileItStays($module, function () use ($module, $version): bool {
            $this->kept->noteThatRan($module->name()->value, $version);

            return true;
        });

        $pieces = $this->ask($module);

        if ($pieces instanceof PolicyPiecesDTO) {
            return $this->whileItStays($module, fn (): bool => $this->kept->keep($pieces, $version))
                ? PolicyPiecesReviewOutcome::Kept
                : PolicyPiecesReviewOutcome::Unchanged;
        }

        return $this->whileItStays($module, fn (): bool => $this->kept->forget($module->name()->value))
            ? PolicyPiecesReviewOutcome::Forgotten
            : PolicyPiecesReviewOutcome::Unchanged;
    }

    /**
     * What the module says now, or null when it says it keeps nothing about people. In Spanish, like the reader.
     *
     * @throws PiecesRefused
     */
    private function ask(Module $module): ?PolicyPiecesDTO
    {
        $name = $module->name()->value;
        $unreadable = $this->registry->markedUnreadable()[$name] ?? null;

        if ($unreadable !== null) {
            throw new PiecesRefused('-', $unreadable);
        }

        $language = $this->app->getLocale();

        try {
            $this->app->setLocale(PrivacyPolicyPiecesReader::LANGUAGE);
            $provider = $this->loader->providerOf($module);

            if (! $provider instanceof ModuleServiceProvider) {
                throw new PiecesRefused('-', 'no_code');
            }

            try {
                $classes = $provider->registerPrivacyPolicyPieces();
                $keepsNothing = $provider->keepsNoPersonalData();
                $sources = $provider->registerPersonalDataSources();
            } catch (Throwable $exception) {
                throw new PiecesRefused('-', 'hook', $exception::class);
            }

            if ($keepsNothing && $classes !== []) {
                throw new PiecesRefused('-', 'contradiction');
            }

            if ($keepsNothing && $sources !== []) {
                throw new PiecesRefused('-', 'sources_contradiction');
            }

            if ($keepsNothing) {
                return null;
            }

            if ($classes === []) {
                throw new PiecesRefused('-', 'undeclared');
            }

            return $this->builder->build($name, array_values($classes));
        } finally {
            $this->app->setLocale($language);
        }
    }

    /**
     * Writes only while the module is still installed, at the version that was asked: the uninstall deletes its
     * row before it settles the copy, so this never leaves one behind it.
     *
     * @param  Closure(): bool  $write
     */
    private function whileItStays(Module $module, Closure $write): bool
    {
        return DB::transaction(function () use ($module, $write): bool {
            $version = ModuleModel::query()->where('name', $module->name()->value)->lockForUpdate()->value('version');

            if ($version !== $module->version()->value()) {
                throw new PiecesRefused('-', 'changing');
            }

            return $write();
        });
    }

    /**
     * The version of the code that is asked, which the database only follows.
     *
     * @throws PiecesRefused
     */
    private function versionOnDisk(Module $module): string
    {
        try {
            return ModuleVersion::fromString($this->manifests->read($this->paths->resolve($module).'/module.json')->version)->value();
        } catch (Throwable $exception) {
            throw new PiecesRefused('-', 'no_code', $exception::class);
        }
    }
}
