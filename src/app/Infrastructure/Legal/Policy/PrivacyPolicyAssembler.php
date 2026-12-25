<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Analytics\DTOs\AnalyticsInstallationDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyPiecesSetDTO;
use App\Application\Legal\DTOs\UsageMeasurementDTO;
use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesReaderInterface;
use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Legal\Pieces\PiecesBuilder;
use App\Infrastructure\Legal\Pieces\PiecesRefused;
use App\Infrastructure\Legal\Reserves\PolicyReserves;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Scoped. See PrivacyPolicyAssemblerInterface. For each module that may keep data about people the text is,
 * in this order: the module's own pieces, when it declares them and they can be read, or the core's reserve
 * for it (PolicyReserves), or nothing, and then the module is listed as without text. A module whose pieces
 * are refused or that did not load is listed too, with its reserve in its place, and the answer is not complete.
 */
final class PrivacyPolicyAssembler implements PrivacyPolicyAssemblerInterface
{
    public const string WARNING_PREFIX = 'privacy_assembly:warned:';

    private readonly DailyWarnings $warnings;

    private readonly PiecesBuilder $builder;

    private ?PolicyAssemblyDTO $assembled = null;

    public function __construct(
        private readonly PrivacyPolicyPiecesReaderInterface $reader,
        private readonly UninstalledModulesInterface $uninstalled,
        private readonly ModuleRepositoryInterface $modules,
        private readonly AnalyticsConfigurationInterface $analytics,
        private readonly Container $container,
        ?Cache $cache = null,
    ) {
        $this->builder = new PiecesBuilder($container);
        $this->warnings = new DailyWarnings(
            self::WARNING_PREFIX,
            fn (): Cache => $cache ?? $this->container->make(Cache::class),
        );
    }

    public function assemble(): PolicyAssemblyDTO
    {
        if ($this->assembled instanceof PolicyAssemblyDTO) {
            return $this->assembled;
        }

        // The pieces are read in Spanish by the reader, whatever the language of the request
        return $this->assembled = $this->build();
    }

    private function build(): PolicyAssemblyDTO
    {
        $set = $this->reader->read();

        /** @var array<string, PolicyPiecesDTO> $pieces */
        $pieces = [];

        foreach ($set->modules as $own) {
            $pieces[$own->module] = $own;
        }

        $ownText = array_keys($pieces);
        $reserves = [];
        $gaps = [];

        foreach ($set->unreadable as $module) {
            $this->stand($module, PolicyGapReason::Unreadable, $pieces, $reserves, $gaps, $set->problems[$module]['reason'] ?? null, $set->problems[$module]['class'] ?? null);
        }

        foreach ($set->broken as $module) {
            $this->stand($module, PolicyGapReason::NotLoaded, $pieces, $reserves, $gaps);
        }

        // Modules that may keep data and say nothing: the reserve is what they have, and no reserve leaves a gap
        foreach ([...$set->undeclared, ...$this->inactive($set)] as $module) {
            if (isset($pieces[$module])) {
                continue;
            }

            $reserve = $this->reserve($module);

            if ($reserve instanceof PolicyPiecesDTO) {
                $pieces[$module] = $reserve;
                $reserves[] = $module;
            } else {
                $gaps[] = new PolicyGapDTO($module, PolicyGapReason::NoText, false);
            }
        }

        ksort($pieces);
        usort($gaps, static fn (PolicyGapDTO $a, PolicyGapDTO $b): int => [$a->module, $a->reason->value] <=> [$b->module, $b->reason->value]);
        sort($reserves);
        sort($ownText);

        $measurementRead = true;
        $usage = $this->usage($measurementRead);

        return new PolicyAssemblyDTO(
            (new PolicyWriter(array_values($pieces), $usage))->write(),
            $gaps,
            array_values(array_unique($reserves)),
            $ownText,
            $set->modulesRead,
            measurementRead: $measurementRead,
        );
    }

    /**
     * What the site measures of its use. When it cannot be read, the section of statistics is written, without its
     * optional lines, and the answer says it is not complete: a policy that keeps quiet about a measurement is worse.
     */
    private function usage(bool &$read): UsageMeasurementDTO
    {
        try {
            // Without the tool installed nothing is measured, whatever the settings say
            if (! $this->analytics->installation() instanceof AnalyticsInstallationDTO) {
                return new UsageMeasurementDTO;
            }

            // ConfiguredAnalytics answers «off» when the settings cannot be read, so they are read here first:
            // this one throws, and a site that may be measuring never gets a policy that keeps quiet about it
            $this->container->make(AnalyticsSettingsServiceInterface::class)->current();

            if (! $this->analytics->enabled()) {
                return new UsageMeasurementDTO;
            }

            return new UsageMeasurementDTO(
                measured: true,
                heatmaps: $this->analytics->heatmapPaths() !== [],
                errors: $this->analytics->capturesErrors(false),
                panel: $this->analytics->measuresPanel(),
            );
        } catch (Throwable $exception) {
            $read = false;
            $this->warnings->warn('analytics', 'It could not be read whether the site measures its use, so the privacy policy is assembled with its section of statistics.', ['exception' => $exception::class]);

            return new UsageMeasurementDTO(measured: true);
        }
    }

    /**
     * A module that cannot say its own text: its reserve says what the core knows, and the answer says so.
     *
     * @param  array<string, PolicyPiecesDTO>  $pieces
     * @param  list<string>  $reserves
     * @param  list<PolicyGapDTO>  $gaps
     */
    private function stand(string $module, PolicyGapReason $reason, array &$pieces, array &$reserves, array &$gaps, ?string $cause = null, ?string $class = null): void
    {
        // Its own pieces were read before it failed to load: they stay, and the gap stays too
        $reserve = isset($pieces[$module]) ? null : $this->reserve($module);

        if ($reserve instanceof PolicyPiecesDTO) {
            $pieces[$module] = $reserve;
            $reserves[] = $module;
        }

        $gaps[] = new PolicyGapDTO($module, $reason, $reserve instanceof PolicyPiecesDTO, $cause, $class);
    }

    /**
     * The modules installed that are not running and may keep data about people, by their name. An uninstalled
     * one is known by the name people read, so it is mapped back to its module names when the core can (two
     * uninstalled modules may be read alike). One that says it keeps nothing about people is left out even when
     * it is off: its provider is asked, as for the uninstalled ones.
     *
     * @return list<string>
     */
    private function inactive(PolicyPiecesSetDTO $set): array
    {
        if ($set->inactive === []) {
            return [];
        }

        $byLabel = [];

        try {
            foreach ($this->uninstalled->labels() as $name => $label) {
                $byLabel[$label][] = (string) $name;
            }
        } catch (Throwable $exception) {
            $this->warnings->warn('labels', 'The uninstalled modules could not be read, so they are named by what people read.', ['exception' => $exception::class]);
        }

        $names = [];

        foreach ($set->inactive as $entry) {
            if (isset($byLabel[$entry])) {
                array_push($names, ...$byLabel[$entry]);
            } elseif ($this->mayKeepData($entry)) {
                $names[] = $entry;
            }
        }

        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * Whether a module installed but not running may keep data about people. Anything that cannot be told is yes.
     */
    private function mayKeepData(string $name): bool
    {
        try {
            $module = $this->modules->findByName(new ModuleName($name));

            return ! $module instanceof Module || $this->uninstalled->mayLeavePersonalData($module);
        } catch (Throwable) {
            return true;
        }
    }

    private function reserve(string $module): ?PolicyPiecesDTO
    {
        $class = PolicyReserves::classFor($module);

        if ($class === null) {
            return null;
        }

        try {
            return $this->builder->build($module, [$class]);
        } catch (PiecesRefused $refused) {
            // A reserve is the core's own: this is a bug to fix, and the module is left without text meanwhile
            $this->warnings->warn('reserve|'.$module, 'The core\'s reserve for a module cannot be used, so the module is left without text.', ['module' => $module, 'reason' => $refused->reason, 'class' => $refused->class]);

            return null;
        } catch (Throwable $exception) {
            $this->warnings->warn('reserve|'.$module, 'The core\'s reserve for a module cannot be built, so the module is left without text.', ['module' => $module, 'exception' => $exception::class]);

            return null;
        }
    }
}
