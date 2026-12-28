<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Analytics\DTOs\AnalyticsInstallationDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Application\Legal\DTOs\KeptPolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyModuleTextDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyPiecesSetDTO;
use App\Application\Legal\DTOs\UsageMeasurementDTO;
use App\Application\Legal\Services\KeptPolicyPiecesInterface;
use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesReaderInterface;
use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Legal\Enums\PolicyTextOrigin;
use App\Domain\Modules\Entities\Module;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Infrastructure\Legal\Pieces\PiecesBuilder;
use App\Infrastructure\Legal\Pieces\PiecesRefused;
use App\Infrastructure\Legal\Reserves\PolicyReserves;
use App\Infrastructure\Modules\Services\ModuleDataVersion;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Scoped. See PrivacyPolicyAssemblerInterface. For each module that may keep data about people the text is,
 * in this order: the module's own pieces, when it declares them and they can be read, or the copy kept of
 * what it said (core#1288), or the core's reserve for it (PolicyReserves), or nothing, and then the module is
 * listed as without text. A module whose pieces are refused or that did not load is listed too, whatever
 * stands in its place, and so is one whose copy cannot be read or is not of the version whose data is there:
 * the answer is not complete.
 */
final class PrivacyPolicyAssembler implements PrivacyPolicyAssemblerInterface
{
    public const string WARNING_PREFIX = 'privacy_assembly:warned:';

    private readonly DailyWarnings $warnings;

    private readonly PiecesBuilder $builder;

    private ?PolicyAssemblyDTO $assembled = null;

    public function __construct(
        private readonly PrivacyPolicyPiecesReaderInterface $reader,
        private readonly KeptPolicyPiecesInterface $kept,
        private readonly UninstalledModulesInterface $uninstalled,
        private readonly ModuleRepositoryInterface $modules,
        private readonly AnalyticsConfigurationInterface $analytics,
        private readonly ModuleDataVersion $dataVersion,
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
        $off = $this->inactive($set);
        $silent = [...$set->undeclared, ...array_keys($off)];

        // Whoever says nothing now: what was kept of it, or the core's reserve
        $wanted = array_values(array_diff([...$set->unreadable, ...$set->broken, ...$silent], $ownText));
        $copies = $this->kept->read($wanted);
        $kept = [];
        $reserves = [];
        $gaps = [];

        foreach (array_unique($wanted) as $module) {
            $copy = $copies->texts[$module] ?? null;
            $text = $copy instanceof KeptPolicyPiecesDTO ? $copy->pieces : $this->reserve($module);

            if ($copy instanceof KeptPolicyPiecesDTO) {
                $kept[$module] = $copy->version;
            } elseif ($text instanceof PolicyPiecesDTO) {
                $reserves[] = $module;
            }

            if ($text instanceof PolicyPiecesDTO) {
                $pieces[$module] = $text;
            }

            // One that runs and says nothing lost its declaration on the way, or changed what it keeps
            if ($copy instanceof KeptPolicyPiecesDTO && in_array($module, $silent, true) && (! isset($off[$module]) || ! $this->isOfItsData($module, $copy, $off[$module]))) {
                $gaps[] = new PolicyGapDTO($module, PolicyGapReason::KeptTextOutdated, false, keptTextUsed: true);
            }

            if (in_array($module, $copies->unreadable, true)) {
                $gaps[] = new PolicyGapDTO($module, PolicyGapReason::KeptTextUnreadable, $text instanceof PolicyPiecesDTO);
            }

            if (! $text instanceof PolicyPiecesDTO && in_array($module, $silent, true)) {
                $gaps[] = new PolicyGapDTO($module, PolicyGapReason::NoText, false);
            }
        }

        // Listed whatever stands in for them: what they say now is not known
        foreach ($set->unreadable as $module) {
            $gaps[] = new PolicyGapDTO($module, PolicyGapReason::Unreadable, in_array($module, $reserves, true), $set->problems[$module]['reason'] ?? null, $set->problems[$module]['class'] ?? null, isset($kept[$module]));
        }

        foreach ($set->broken as $module) {
            $gaps[] = new PolicyGapDTO($module, PolicyGapReason::NotLoaded, in_array($module, $reserves, true), keptTextUsed: isset($kept[$module]));
        }

        ksort($pieces);
        ksort($kept);
        usort($gaps, static fn (PolicyGapDTO $a, PolicyGapDTO $b): int => [$a->module, $a->reason->value] <=> [$b->module, $b->reason->value]);
        sort($reserves);
        sort($ownText);

        $measurementRead = true;
        $usage = $this->usage($measurementRead);

        return new PolicyAssemblyDTO(
            (new PolicyWriter(array_values($pieces), $usage))->write(),
            $gaps,
            $reserves,
            $ownText,
            $set->modulesRead,
            measurementRead: $measurementRead,
            keptTextModules: $kept,
            moduleTexts: $this->moduleTexts($pieces, $kept, $reserves),
            coreTexts: PolicyCoreTexts::fingerprints(array_values($pieces), $usage),
            usage: $usage,
        );
    }

    /**
     * @param  array<string, PolicyPiecesDTO>  $pieces  by module, sorted
     * @param  array<string, string>  $kept  module => version of its copy
     * @param  list<string>  $reserves
     * @return list<PolicyModuleTextDTO>
     */
    private function moduleTexts(array $pieces, array $kept, array $reserves): array
    {
        $texts = [];

        foreach ($pieces as $module => $said) {
            $texts[] = new PolicyModuleTextDTO(
                $module,
                match (true) {
                    isset($kept[$module]) => PolicyTextOrigin::Kept,
                    in_array($module, $reserves, true) => PolicyTextOrigin::Reserve,
                    default => PolicyTextOrigin::Own,
                },
                $kept[$module] ?? $this->installedVersion($module),
                PolicyPiecesFingerprint::of($said),
            );
        }

        return $texts;
    }

    /**
     * Null for one that is not installed, or when it cannot be told: only the text decides what the policy says.
     */
    private function installedVersion(string $module): ?string
    {
        try {
            return $this->modules->findByName(new ModuleName($module))?->version()->value();
        } catch (Throwable) {
            return null;
        }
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
     * The modules installed that are not running and may keep data about people, by their name. An uninstalled
     * one is known by the name people read, so it is mapped back to its module names when the core can (two
     * uninstalled modules may be read alike). One that says it keeps nothing about people is left out even when
     * it is off: its provider is asked, as for the uninstalled ones.
     *
     * @return array<string, 'installed'|'uninstalled'> by module, sorted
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
                $names += array_fill_keys($byLabel[$entry], 'uninstalled');
            } elseif ($this->mayKeepData($entry)) {
                $names[$entry] = 'installed';
            }
        }

        ksort($names, SORT_STRING);

        return $names;
    }

    /**
     * Whether a copy is of the version whose data is there. Anything that cannot be told is no.
     *
     * @param  'installed'|'uninstalled'  $state
     */
    private function isOfItsData(string $name, KeptPolicyPiecesDTO $copy, string $state): bool
    {
        try {
            if ($state === 'uninstalled') {
                return ($this->uninstalled->versions()[$name] ?? null) === $copy->version;
            }

            $module = $this->modules->findByName(new ModuleName($name));

            return $module instanceof Module && $this->dataVersion->of($module, $copy->ranVersion) === $copy->version;
        } catch (Throwable) {
            return false;
        }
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
