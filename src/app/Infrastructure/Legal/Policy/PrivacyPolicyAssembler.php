<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyPiecesSetDTO;
use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesReaderInterface;
use App\Application\Modules\Services\UninstalledModulesInterface;
use App\Domain\Legal\Enums\PolicyGapReason;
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

        // The pieces are translated when they are built: the policy is always written in the same language
        $translator = $this->container->make('translator');
        $previous = (string) $translator->getLocale();

        try {
            $translator->setLocale(PolicyAssemblyDTO::LANGUAGE);

            return $this->assembled = $this->build();
        } finally {
            $translator->setLocale($previous);
        }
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

        return new PolicyAssemblyDTO(
            (new PolicyWriter(array_values($pieces)))->write(),
            $gaps,
            array_values(array_unique($reserves)),
            $ownText,
            $set->modulesRead,
        );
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
        $reserve = $this->reserve($module);

        if ($reserve instanceof PolicyPiecesDTO) {
            $pieces[$module] = $reserve;
            $reserves[] = $module;
        }

        $gaps[] = new PolicyGapDTO($module, $reason, $reserve instanceof PolicyPiecesDTO, $cause, $class);
    }

    /**
     * The modules installed that are not running, by their name. An uninstalled one is known by the name people
     * read, so it is mapped back to its module name when the core can.
     *
     * @return list<string>
     */
    private function inactive(PolicyPiecesSetDTO $set): array
    {
        if ($set->inactive === []) {
            return [];
        }

        try {
            $names = array_flip($this->uninstalled->labels());
        } catch (Throwable $exception) {
            $this->warnings->warn('labels', 'The uninstalled modules could not be read, so they are named by what people read.', ['exception' => $exception::class]);
            $names = [];
        }

        return array_map(static fn (string $module): string => $names[$module] ?? $module, $set->inactive);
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
