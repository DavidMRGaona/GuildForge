<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Pieces;

use App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface;
use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyPiecesSetDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Application\Legal\Services\PrivacyPolicyPiecesReaderInterface;
use App\Application\Legal\Services\PrivacyPolicyPiecesRegistryInterface;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Throwable;

/**
 * Scoped. See PrivacyPolicyPiecesReaderInterface: a module with anything wrong says nothing and is listed
 * as unreadable.
 */
final class PrivacyPolicyPiecesReader implements PrivacyPolicyPiecesReaderInterface
{
    public const string WARNING_PREFIX = 'privacy_pieces:warned:';

    public const int MAX_USES = 12;

    public const int MAX_CATEGORIES = 8;

    public const int MAX_LINES = 12;

    public const int MAX_ITEMS_PER_SLOT = 10;

    private readonly DailyWarnings $warnings;

    private ?PolicyPiecesSetDTO $read = null;

    public function __construct(
        private readonly PrivacyPolicyPiecesRegistryInterface $registry,
        private readonly Container $container,
        ?Cache $cache = null,
    ) {
        $this->warnings = new DailyWarnings(
            self::WARNING_PREFIX,
            fn (): Cache => $cache ?? $this->container->make(Cache::class),
        );
    }

    public function read(): PolicyPiecesSetDTO
    {
        if ($this->read instanceof PolicyPiecesSetDTO) {
            return $this->read;
        }

        /** @var array<string, list<class-string>> $byModule */
        $byModule = [];

        foreach ($this->registry->classes() as $class => $module) {
            $byModule[$module][] = $class;
        }

        $unreadable = [];

        foreach ($this->registry->markedUnreadable() as $module => $reason) {
            $unreadable[$module] = true;
            $this->warn($module, '-', $reason);
        }

        $modules = [];

        foreach ($byModule as $module => $classes) {
            if (isset($unreadable[$module])) {
                continue;
            }

            try {
                $modules[$module] = $this->readModule($module, $classes);
            } catch (Throwable $exception) {
                $unreadable[$module] = true;

                if ($exception instanceof PiecesRefused) {
                    $this->warn($module, $exception->class, $exception->reason);
                } else {
                    // A piece the module could not even build (a text too long, markup) or a class that broke
                    $this->warn($module, '-', $exception instanceof InvalidArgumentException ? 'invalid' : 'build', $exception::class);
                }
            }
        }

        ksort($modules);
        $unreadableModules = array_keys($unreadable);
        sort($unreadableModules);

        // A module that is unreadable says nothing, so it is never taken for one that has no piece
        $undeclared = array_values(array_diff($this->registry->undeclared(), $unreadableModules, array_keys($modules)));

        return $this->read = new PolicyPiecesSetDTO(array_values($modules), $unreadableModules, $undeclared);
    }

    /**
     * @param  list<class-string>  $classes
     */
    private function readModule(string $module, array $classes): PolicyPiecesDTO
    {
        $uses = $categories = $retention = $recipients = $transfers = $leaving = $items = [];

        foreach ($classes as $class) {
            $pieces = $this->container->make($class);

            if (! $pieces instanceof PrivacyPolicyPiecesInterface) {
                throw new PiecesRefused($class, 'contract');
            }

            array_push(
                $uses,
                ...$this->listOf($pieces->uses(), PolicyUseDTO::class, $class),
            );
            array_push($categories, ...$this->listOf($pieces->categories(), PolicyCategoryDTO::class, $class));
            array_push($retention, ...$this->listOf($pieces->retention(), PolicyLineDTO::class, $class));
            array_push($recipients, ...$this->listOf($pieces->recipients(), PolicyLineDTO::class, $class));
            array_push($transfers, ...$this->listOf($pieces->transfers(), PolicyLineDTO::class, $class));
            array_push($leaving, ...$this->listOf($pieces->leaving(), PolicyLineDTO::class, $class));
            array_push($items, ...$this->listOf($pieces->listItems(), PolicyListItemDTO::class, $class));
        }

        $keys = [];

        foreach ($uses as $use) {
            $key = SiteBlockKey::tryFrom($use->key);

            if (! $key instanceof SiteBlockKey || $key->owner() !== $module) {
                throw new PiecesRefused($classes[0], 'owner');
            }

            if (isset($keys[$use->key])) {
                throw new PiecesRefused($classes[0], 'duplicate');
            }

            $keys[$use->key] = true;
        }

        $perSlot = [];

        foreach ($items as $item) {
            $perSlot[$item->slot->value] = ($perSlot[$item->slot->value] ?? 0) + 1;

            if ($perSlot[$item->slot->value] > self::MAX_ITEMS_PER_SLOT) {
                throw new PiecesRefused($classes[0], 'too_many');
            }
        }

        if (count($uses) > self::MAX_USES || count($categories) > self::MAX_CATEGORIES || max(count($retention), count($recipients), count($transfers), count($leaving)) > self::MAX_LINES) {
            throw new PiecesRefused($classes[0], 'too_many');
        }

        usort($uses, static fn (PolicyUseDTO $a, PolicyUseDTO $b): int => [$a->order, $a->key] <=> [$b->order, $b->key]);
        usort($categories, static fn (PolicyCategoryDTO $a, PolicyCategoryDTO $b): int => [$a->order, $a->label] <=> [$b->order, $b->label]);

        foreach ([&$retention, &$recipients, &$transfers, &$leaving] as &$lines) {
            usort($lines, static fn (PolicyLineDTO $a, PolicyLineDTO $b): int => [$a->order, $a->text] <=> [$b->order, $b->text]);
        }

        unset($lines);
        usort($items, static fn (PolicyListItemDTO $a, PolicyListItemDTO $b): int => [$a->slot->value, $a->order, $a->text] <=> [$b->slot->value, $b->order, $b->text]);

        return new PolicyPiecesDTO($module, $uses, $categories, $retention, $recipients, $transfers, $leaving, $items);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $type
     * @param  class-string  $class
     * @return list<T>
     */
    private function listOf(mixed $values, string $type, string $class): array
    {
        if (! is_array($values) || ! array_is_list($values)) {
            throw new PiecesRefused($class, 'shape');
        }

        foreach ($values as $value) {
            if (! $value instanceof $type) {
                throw new PiecesRefused($class, 'shape');
            }
        }

        return $values;
    }

    private function warn(string $module, string $class, string $reason, ?string $exception = null): void
    {
        // Never the message of an exception: a module's text may carry what a person can see
        $this->warnings->warn('pieces|'.$module.'|'.$class.'|'.$reason, 'The privacy policy pieces of a module cannot be used, so the module is left out and listed as unreadable.', array_filter([
            'module' => $module,
            'class' => $class,
            'reason' => $reason,
            'exception' => $exception,
        ], static fn (?string $value): bool => $value !== null && $value !== '-'));
    }
}
