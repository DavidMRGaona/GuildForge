<?php

declare(strict_types=1);

namespace App\Infrastructure\PeriodSources;

use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PeriodSources\Contracts\PeriodSourceInterface;
use App\Application\PeriodSources\DTOs\PeriodSourceRegistrationDTO;
use App\Application\PeriodSources\Services\PeriodSourceRegistryInterface;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;
use App\Infrastructure\Support\DailyWarnings;
use Closure;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * How the sources of a period contract are asked, failing closed per source (core#1021, core#1333).
 * Sources are built per call, so none keeps one request's state. Each contract says what to ask and
 * how to check the answer; whether a source can be asked at all is decided here, once for all.
 *
 * A module that should be running and is not (core#1055: enabled and compatible, but not loaded) may
 * have had sources that never registered, so it is unavailable too, never taken for one without them.
 *
 * @template TSource of PeriodSourceInterface
 */
abstract readonly class PeriodSourcesReader
{
    public function __construct(
        private PeriodSourceRegistryInterface $registry,
        private Container $container,
        private DailyWarnings $warnings,
        private InactiveModulesInterface $modules,
    ) {}

    /**
     * The contract every source must implement.
     *
     * @return class-string<TSource>
     */
    abstract protected function contract(): string;

    /** What a warning of this contract says */
    abstract protected function warningMessage(): string;

    /** The name of a source as consumers get it; what comes out empty is no name */
    protected function cleanLabel(string $label): string
    {
        return trim($label);
    }

    /**
     * @template TAnswer
     *
     * @param  Closure(PeriodSourceRegistrationDTO, TSource, string): (TAnswer|null)  $ask  gets the registration, the source and its type; answers null when it is refused, already warned
     * @return PeriodSourcesReading<TAnswer>
     */
    protected function readSources(Closure $ask): PeriodSourcesReading
    {
        /** @var array<string, true> $unavailable */
        $unavailable = [];
        /** @var array<string, non-empty-list<array{PeriodSourceRegistrationDTO, TSource}>> $byType */
        $byType = [];

        foreach ($this->registry->unreadableModules() as $module) {
            $this->warnAboutModule($module, 'unreadable_hook');
            $unavailable[$module] = true;
        }

        $notRunning = $this->modulesNotRunning();
        foreach ($notRunning->broken ?? [] as $module) {
            $this->warnAboutModule($module, 'module_not_loaded');
            $unavailable[$module] = true;
        }

        foreach ($this->registry->all() as $registration) {
            $built = $this->build($registration);

            if ($built === null) {
                $unavailable[$this->owner($registration)] = true;

                continue;
            }

            [$type, $source] = $built;
            $byType[$type][] = [$registration, $source];
        }

        ksort($byType, SORT_STRING);
        ksort($unavailable, SORT_STRING);
        $sources = [];

        foreach ($byType as $type => $registered) {
            $sources[] = $this->answerOf($type, $registered, $ask);
        }

        $uninstalled = $notRunning->uninstalled ?? [];

        return new PeriodSourcesReading(
            $sources,
            array_keys($unavailable),
            ! $notRunning instanceof ModulesNotRunningDTO,
            array_values(array_diff($notRunning->inactive ?? [], $uninstalled)),
            $uninstalled,
        );
    }

    /**
     * Told once a day per source, reason and details. An exception goes by its class only: a message
     * may carry what a person entered.
     *
     * @param  array<string, string|null>  $details  what else tells this warning from another of the same reason; nulls are left out
     */
    protected function warn(PeriodSourceRegistrationDTO $registration, string $reason, ?string $type, ?string $exception = null, array $details = []): void
    {
        $this->warnings->warn(
            implode('|', [$registration->class, $reason, ...array_values($details)]),
            $this->warningMessage(),
            array_filter([
                'source' => $registration->class,
                'type' => $type,
                'module' => $this->owner($registration),
                'reason' => $reason,
                ...$details,
                'exception' => $exception,
            ], static fn (?string $value): bool => $value !== null),
        );
    }

    /** Null (warned) when it cannot be known */
    private function modulesNotRunning(): ?ModulesNotRunningDTO
    {
        try {
            return $this->modules->read();
        } catch (Throwable $exception) {
            $this->warnings->warn('modules_unreadable', $this->warningMessage(), ['reason' => 'modules_unreadable', 'exception' => $exception::class]);

            return null;
        }
    }

    /**
     * The type and its source, or null (warned) when it cannot be asked: it does not build, is not a
     * source, or its type is invalid or somebody else's.
     *
     * @return array{string, TSource}|null
     */
    private function build(PeriodSourceRegistrationDTO $registration): ?array
    {
        $contract = $this->contract();

        try {
            $source = $this->container->make($registration->class);

            if (! $source instanceof $contract) {
                $this->warn($registration, 'not_a_source', null);

                return null;
            }

            $type = SiteBlockKey::tryFrom($source->type());
        } catch (Throwable $exception) {
            $this->warn($registration, 'unbuildable', null, $exception::class);

            return null;
        }

        // A module named `core`, or a type named after somebody else, would pass for theirs
        if ($type?->owner() !== $this->owner($registration) || $registration->module === SiteBlockKey::CORE_OWNER) {
            $this->warn($registration, 'invalid_type', $type?->value);

            return null;
        }

        return [$type->value, $source];
    }

    /**
     * @template TAnswer
     *
     * @param  non-empty-list<array{PeriodSourceRegistrationDTO, TSource}>  $registered
     * @param  Closure(PeriodSourceRegistrationDTO, TSource, string): (TAnswer|null)  $ask
     * @return array{type: string, label: string, answer: TAnswer|null}
     */
    private function answerOf(string $type, array $registered, Closure $ask): array
    {
        [$registration, $source] = $registered[0];
        $label = $this->label($registration, $source, $type);

        // Which of the two is right is not known, and both together could count a thing twice
        if (count($registered) > 1) {
            foreach ($registered as [$duplicated]) {
                $this->warn($duplicated, 'duplicate_type', $type);
            }

            return ['type' => $type, 'label' => $label ?? $type, 'answer' => null];
        }

        return ['type' => $type, 'label' => $label ?? $type, 'answer' => $label === null ? null : $ask($registration, $source, $type)];
    }

    /** Null (warned) when it throws or is blank */
    private function label(PeriodSourceRegistrationDTO $registration, PeriodSourceInterface $source, string $type): ?string
    {
        try {
            $label = $this->cleanLabel($source->label());
        } catch (Throwable $exception) {
            $this->warn($registration, 'no_label', $type, $exception::class);

            return null;
        }

        if ($label === '') {
            $this->warn($registration, 'no_label', $type);

            return null;
        }

        return $label;
    }

    private function owner(PeriodSourceRegistrationDTO $registration): string
    {
        return $registration->module ?? SiteBlockKey::CORE_OWNER;
    }

    private function warnAboutModule(string $module, string $reason): void
    {
        $this->warnings->warn($module.'|'.$reason, $this->warningMessage(), ['module' => $module, 'reason' => $reason]);
    }
}
