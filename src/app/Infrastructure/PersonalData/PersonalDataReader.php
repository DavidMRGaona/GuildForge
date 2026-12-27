<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData;

use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\Contracts\ExportsPersonalDataInBatches;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataDescriptionsResultDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasuresResultDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportsResultDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceDescriptionDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceExportResultDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceRegistrationDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceSetDTO;
use App\Application\PersonalData\Enums\PersonalDataReadOutcome;
use App\Application\PersonalData\PersonalDataBatches;
use App\Application\PersonalData\PersonalDataContractChecks;
use App\Application\PersonalData\Services\PersonalDataBatchReaderInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\PersonalData\Sources\AccountPersonalDataSource;
use App\Infrastructure\Support\DailyWarnings;
use Closure;
use Generator;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads personal data sources for their consumers (core#1055), failing closed as a whole: a call over
 * every source answers only when every registered source answered, all of them taken from one lookup
 * of the registry. Anything the registry could not
 * offer (refused, duplicated or unbuildable classes) fails every such call before any source is
 * asked, until it is fixed, and the failing keys or classes are named in the result so the panel can
 * say what to fix. Installed modules that are not running (disabled, or refused as incompatible) do
 * not block anything: every answer names them in `inactiveModules`, so none looks complete without
 * saying what was left out; if they cannot be read, every call fails. An enabled, compatible module
 * that did not load is broken, not inactive: every call fails and names it. A running module that
 * offers no source and does not say it keeps nothing is named in `undeclaredModules`. Each source is built from the
 * container per call, so it never carries one request's state into another. Warnings name the source
 * and the reason, an exception only by its class, never the person. Bound scoped.
 */
final readonly class PersonalDataReader implements PersonalDataBatchReaderInterface, PersonalDataReaderInterface
{
    /** Named in `failedSources` when the installed modules could not be read */
    public const string MODULES = 'modules';

    private DailyWarnings $warnings;

    private SourceReadingWatch $watch;

    /**
     * @param  Cache|null  $cache  where warnings are remembered; the default store, asked for only when warning
     */
    public function __construct(
        private PersonalDataSourceRegistryInterface $registry,
        private Application $container,
        private InactiveModulesInterface $inactiveModules,
        ?Cache $cache = null,
    ) {
        $this->warnings = new DailyWarnings(
            PersonalDataSourceRegistry::WARNING_PREFIX,
            fn (): Cache => $cache ?? $this->container->make(Cache::class),
        );
        $this->watch = $container->make(SourceReadingWatch::class);
    }

    public function describe(): PersonalDataDescriptionsResultDTO
    {
        $set = $this->registry->resolve();

        $modules = $this->modulesNotRunning();
        $blocking = $this->blocking($set, $modules);

        if ($blocking !== [] || ! $modules instanceof ModulesNotRunningDTO) {
            return PersonalDataDescriptionsResultDTO::failed($blocking);
        }

        $registrations = $set->sources;

        $sources = [];
        $failed = [];

        foreach ($registrations as $registration) {
            $source = $this->build($registration);
            $label = $source instanceof PersonalDataSourceInterface ? $this->label($registration, $source) : null;

            if ($label === null) {
                $failed[] = $registration->key;

                continue;
            }

            try {
                $categories = $source->describe();
            } catch (Throwable $exception) {
                $this->warn($registration, 'describe', $exception);
                $failed[] = $registration->key;

                continue;
            }

            // Whatever its PHPDoc says, a module may answer anything
            if ($categories === [] || ! PersonalDataContractChecks::isListOf($categories, PersonalDataCategoryDTO::class)) {
                $this->warn($registration, 'invalid_categories');
                $failed[] = $registration->key;

                continue;
            }

            $sources[] = new PersonalDataSourceDescriptionDTO($registration->key, $label, $registration->module, $categories);
        }

        return $failed === [] ? PersonalDataDescriptionsResultDTO::read($sources, $modules->inactive, $this->undeclared($modules)) : PersonalDataDescriptionsResultDTO::failed($failed);
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportsResultDTO
    {
        $set = $this->registry->resolve();

        $modules = $this->modulesNotRunning();
        $blocking = $this->blocking($set, $modules);

        if ($blocking !== [] || ! $modules instanceof ModulesNotRunningDTO) {
            return PersonalDataExportsResultDTO::failed($blocking);
        }

        $registrations = $set->sources;

        $exports = [];
        $failed = [];

        foreach ($registrations as $registration) {
            $export = $this->export($registration, $subject);

            if ($export instanceof PersonalDataSourceExportDTO) {
                $exports[] = $export;
            } else {
                $failed[] = $registration->key;
            }
        }

        return $failed === [] ? PersonalDataExportsResultDTO::read($exports, $modules->inactive, $this->undeclared($modules)) : PersonalDataExportsResultDTO::failed($failed);
    }

    public function exportFrom(string $key, PersonalDataSubject $subject): PersonalDataSourceExportResultDTO
    {
        $set = $this->registry->resolve();

        // While anything cannot be offered, no answer is given: it may be this key's source, or
        // one of its rows' other half
        if ($this->blocking($set, $this->modulesNotRunning()) !== []) {
            return PersonalDataSourceExportResultDTO::failed();
        }

        $registration = $set->find($key);

        if (! $registration instanceof PersonalDataSourceRegistrationDTO) {
            return PersonalDataSourceExportResultDTO::missing();
        }

        $export = $this->export($registration, $subject);

        return $export instanceof PersonalDataSourceExportDTO ? PersonalDataSourceExportResultDTO::read($export) : PersonalDataSourceExportResultDTO::failed();
    }

    public function readInBatches(string $key, PersonalDataSubject $subject, Closure $take): PersonalDataReadOutcome
    {
        $set = $this->registry->resolve();

        // As exportFrom()
        if ($this->blocking($set, $this->modulesNotRunning()) !== []) {
            return PersonalDataReadOutcome::Failed;
        }

        $registration = $set->find($key);

        if (! $registration instanceof PersonalDataSourceRegistrationDTO) {
            return PersonalDataReadOutcome::Missing;
        }

        $source = $this->build($registration);

        if (! $source instanceof PersonalDataSourceInterface || $this->label($registration, $source) === null) {
            return PersonalDataReadOutcome::Failed;
        }

        return $this->watch->during($key, fn (): PersonalDataReadOutcome => $this->takeBatches($registration, $this->batchesOf($source, $subject), $take));
    }

    /**
     * The source runs only when the next batch is asked for, so what `$take` throws is never blamed on it.
     *
     * @param  Generator<int, mixed>  $batches
     * @param  Closure(PersonalDataExportDTO): void  $take
     */
    private function takeBatches(PersonalDataSourceRegistrationDTO $registration, Generator $batches, Closure $take): PersonalDataReadOutcome
    {
        $sequence = new PersonalDataBatches;
        $started = false;

        while (true) {
            try {
                if ($started) {
                    $batches->next();
                }

                $started = true;

                if (! $batches->valid()) {
                    return PersonalDataReadOutcome::Read;
                }

                $batch = $sequence->accept($batches->current());
            } catch (Throwable $exception) {
                $this->warn($registration, 'export', $exception);

                return PersonalDataReadOutcome::Failed;
            }

            if (! $batch->isEmpty()) {
                $take($batch);
            }

            // Let go before the next one is made
            unset($batch);
        }
    }

    /**
     * @return Generator<int, mixed>
     */
    private function batchesOf(PersonalDataSourceInterface $source, PersonalDataSubject $subject): Generator
    {
        if (! $source instanceof ExportsPersonalDataInBatches) {
            yield $source->exportFor($subject);

            return;
        }

        foreach ($source->exportInBatches($subject) as $batch) {
            yield $batch;
            unset($batch);
        }
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasuresResultDTO
    {
        return $this->eraseInTransaction($subject, keep: true);
    }

    public function previewErasure(PersonalDataSubject $subject): PersonalDataErasuresResultDTO
    {
        return $this->eraseInTransaction($subject, keep: false);
    }

    /**
     * The same erasure for both, so a preview never says something the erasure would not: only how
     * its transaction ends differs. Rolling back drops what the sources left for the commit too.
     */
    private function eraseInTransaction(PersonalDataSubject $subject, bool $keep): PersonalDataErasuresResultDTO
    {
        $set = $this->registry->resolve();

        $modules = $this->modulesNotRunning();
        $blocking = $this->blocking($set, $modules);

        if ($blocking !== [] || ! $modules instanceof ModulesNotRunningDTO) {
            return PersonalDataErasuresResultDTO::failed($blocking);
        }

        $registrations = $set->sources;

        /** @var array<string, PersonalDataSourceErasureDTO> $erasures */
        $erasures = [];

        try {
            DB::transaction(function () use ($registrations, $subject, $keep, &$erasures): void {
                $userId = $subject->userId();
                if ($userId !== null) {
                    AccountRowLock::hold($userId);
                }

                foreach ($this->inErasureOrder($registrations) as $registration) {
                    $erasures[$registration->key] = $this->erase($registration, $subject);
                }

                if (! $keep) {
                    throw new PersonalDataErasurePreviewed;
                }
            });
        } catch (PersonalDataErasurePreviewed) {
            // Every source answered and nothing was kept
        } catch (PersonalDataSourceFailed $failure) {
            return PersonalDataErasuresResultDTO::failed([$failure->key]);
        } catch (Throwable $exception) {
            // The commit itself, or a source's write that only failed then
            $this->warnings->warn('reader|erase|commit', 'Personal data could not be erased: the transaction failed; nothing was kept.', [
                'reason' => 'commit',
                'exception' => $exception::class,
            ]);

            return PersonalDataErasuresResultDTO::failed(array_map(static fn (PersonalDataSourceRegistrationDTO $registration): string => $registration->key, $registrations));
        }

        ksort($erasures, SORT_STRING);

        return PersonalDataErasuresResultDTO::read(array_values($erasures), $modules->inactive, $this->undeclared($modules));
    }

    /**
     * What keeps any answer from being whole: sources that cannot be offered, enabled modules that
     * did not load (theirs are unknown), or `modules` when the modules could not be read.
     *
     * @return list<string>
     */
    private function blocking(PersonalDataSourceSetDTO $set, ?ModulesNotRunningDTO $modules): array
    {
        return array_values(array_unique([
            ...$set->unavailable,
            ...($modules instanceof ModulesNotRunningDTO ? $modules->broken : [self::MODULES]),
        ]));
    }

    /**
     * Running modules that did not say what they keep (core#1083). One turned off while this process
     * still runs it is already named as inactive.
     *
     * @return list<string>
     */
    private function undeclared(ModulesNotRunningDTO $modules): array
    {
        return array_values(array_diff($this->registry->undeclaredModules(), $modules->inactive));
    }

    /**
     * Null when they cannot be read, since an answer that cannot say what it left out must not
     * look complete.
     */
    private function modulesNotRunning(): ?ModulesNotRunningDTO
    {
        try {
            $modules = $this->inactiveModules->read();
        } catch (Throwable $exception) {
            $this->warnings->warn('reader|modules', 'The installed modules could not be read; personal data calls fail until they can.', [
                'reason' => 'modules',
                'exception' => $exception::class,
            ]);

            return null;
        }

        if ($modules->broken !== []) {
            $this->warnings->warn('reader|broken|'.implode(',', $modules->broken), 'Enabled modules did not load; personal data calls fail until they do.', [
                'reason' => 'not_loaded',
                'modules' => $modules->broken,
            ]);
        }

        return $modules;
    }

    /**
     * Every source but the account first, in key order, and the account last: until then, every
     * other source still finds it as it was.
     *
     * @param  list<PersonalDataSourceRegistrationDTO>  $registrations
     * @return list<PersonalDataSourceRegistrationDTO>
     */
    private function inErasureOrder(array $registrations): array
    {
        $account = array_filter($registrations, static fn (PersonalDataSourceRegistrationDTO $registration): bool => $registration->key === AccountPersonalDataSource::KEY);
        $rest = array_filter($registrations, static fn (PersonalDataSourceRegistrationDTO $registration): bool => $registration->key !== AccountPersonalDataSource::KEY);

        return [...array_values($rest), ...array_values($account)];
    }

    /**
     * Inside the erasure's transaction: anything wrong throws, so every source's writes roll back.
     */
    private function erase(PersonalDataSourceRegistrationDTO $registration, PersonalDataSubject $subject): PersonalDataSourceErasureDTO
    {
        $source = $this->build($registration);
        $label = $source instanceof PersonalDataSourceInterface ? $this->label($registration, $source) : null;

        if ($label === null) {
            throw new PersonalDataSourceFailed($registration->key);
        }

        try {
            $erasure = $this->watch->during($registration->key, static fn (): PersonalDataErasureDTO => $source->eraseFor($subject));
        } catch (Throwable $exception) {
            $this->warn($registration, 'erase', $exception);

            throw new PersonalDataSourceFailed($registration->key);
        }

        return new PersonalDataSourceErasureDTO($registration->key, $label, $registration->module, $erasure);
    }

    private function export(PersonalDataSourceRegistrationDTO $registration, PersonalDataSubject $subject): ?PersonalDataSourceExportDTO
    {
        $source = $this->build($registration);
        $label = $source instanceof PersonalDataSourceInterface ? $this->label($registration, $source) : null;

        if ($label === null) {
            return null;
        }

        try {
            $export = $this->watch->during($registration->key, static fn (): PersonalDataExportDTO => $source->exportFor($subject));
        } catch (Throwable $exception) {
            $this->warn($registration, 'export', $exception);

            return null;
        }

        return new PersonalDataSourceExportDTO($registration->key, $label, $registration->module, $export);
    }

    private function build(PersonalDataSourceRegistrationDTO $registration): ?PersonalDataSourceInterface
    {
        try {
            $source = $this->container->make($registration->class);
            // A class that changed its key since the registry read it would answer for another source
            $matches = $source instanceof PersonalDataSourceInterface && $source->key() === $registration->key;
        } catch (Throwable $exception) {
            $this->warn($registration, 'build', $exception);

            return null;
        }

        if (! $matches) {
            $this->warn($registration, 'key');

            return null;
        }

        return $source;
    }

    private function label(PersonalDataSourceRegistrationDTO $registration, PersonalDataSourceInterface $source): ?string
    {
        try {
            $label = $source->label();
        } catch (Throwable $exception) {
            $this->warn($registration, 'label', $exception);

            return null;
        }

        if (trim($label) === '') {
            $this->warn($registration, 'label');

            return null;
        }

        return $label;
    }

    /**
     * Context names the source and the reason, and an exception only by its class: a source's
     * message may carry the person's data.
     */
    private function warn(PersonalDataSourceRegistrationDTO $registration, string $reason, ?Throwable $exception = null): void
    {
        $context = [
            'key' => $registration->key,
            'module' => $registration->module,
            'class' => $registration->class,
            'reason' => $reason,
        ];

        if ($exception instanceof Throwable) {
            $context['exception'] = $exception::class;
        }

        $this->warnings->warn('reader|'.$registration->key.'|'.$reason, 'A personal data source could not be read; the whole call failed.', $context);
    }
}
