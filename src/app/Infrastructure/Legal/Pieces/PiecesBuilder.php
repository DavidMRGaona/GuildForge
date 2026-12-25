<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Pieces;

use App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface;
use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Exceptions\InvalidPolicyPieceException;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;
use Closure;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * Builds and checks the pieces of one module (core#1278): the rules of the contract in one place, for the
 * pieces a module offers, for the reserves the core keeps for a module that does not offer them yet
 * (core#1285) and for the copies kept of what a module said (core#1288). Throws PiecesRefused, with a
 * closed reason, for anything that cannot be trusted.
 *
 * @internal
 */
final readonly class PiecesBuilder
{
    public const int MAX_USES = 12;

    public const int MAX_CATEGORIES = 8;

    public const int MAX_LINES = 12;

    public const int MAX_ITEMS_PER_SLOT = 10;

    public function __construct(
        private Container $container,
    ) {}

    /**
     * @param  list<class-string>  $classes
     */
    public function build(string $module, array $classes): PolicyPiecesDTO
    {
        $makers = [];

        foreach ($classes as $class) {
            $makers[$class] = fn (): mixed => $this->container->make($class);
        }

        return $this->check($module, $makers);
    }

    /**
     * The same for pieces that are not built by the container.
     *
     * @param  array<class-string, Closure(): mixed>  $makers  the class to blame => what gives its pieces
     */
    public function check(string $module, array $makers): PolicyPiecesDTO
    {
        $uses = $categories = $retention = $recipients = $transfers = $leaving = $items = [];
        $keys = [];
        $perSlot = [];
        $said = 0;

        foreach ($makers as $class => $make) {
            try {
                $pieces = $make();

                if (! $pieces instanceof PrivacyPolicyPiecesInterface) {
                    throw new PiecesRefused($class, 'contract');
                }

                foreach ($this->listOf($pieces->uses(), PolicyUseDTO::class, $class) as $use) {
                    $key = SiteBlockKey::tryFrom($use->key);

                    if (! $key instanceof SiteBlockKey || $key->owner() !== $module) {
                        throw new PiecesRefused($class, 'owner');
                    }

                    if (isset($keys[$use->key])) {
                        throw new PiecesRefused($class, 'duplicate');
                    }

                    $keys[$use->key] = true;
                    $uses[] = $use;
                }

                array_push($categories, ...$this->listOf($pieces->categories(), PolicyCategoryDTO::class, $class));

                foreach ($this->listOf($pieces->retention(), PolicyLineDTO::class, $class) as $line) {
                    // «<strong>Contactos de otras organizaciones:</strong> …»: the core does not add the label
                    if (preg_match('/^<strong>[^<]+:<\/strong> /', $line->text) !== 1) {
                        throw new PiecesRefused($class, 'retention_label');
                    }

                    $retention[] = $line;
                }

                array_push($recipients, ...$this->listOf($pieces->recipients(), PolicyLineDTO::class, $class));
                array_push($transfers, ...$this->listOf($pieces->transfers(), PolicyLineDTO::class, $class));
                array_push($leaving, ...$this->listOf($pieces->leaving(), PolicyLineDTO::class, $class));

                foreach ($this->listOf($pieces->listItems(), PolicyListItemDTO::class, $class) as $item) {
                    $perSlot[$item->slot->value] = ($perSlot[$item->slot->value] ?? 0) + 1;

                    if ($perSlot[$item->slot->value] > self::MAX_ITEMS_PER_SLOT) {
                        throw new PiecesRefused($class, 'too_many');
                    }

                    $items[] = $item;
                }

                if (count($uses) > self::MAX_USES || count($categories) > self::MAX_CATEGORIES || max(count($retention), count($recipients), count($transfers), count($leaving)) > self::MAX_LINES) {
                    throw new PiecesRefused($class, 'too_many');
                }

                // A class with nothing in it (core#1312) would pass the module off as described. One that
                // keeps nothing about people says so with keepsNoPersonalData()
                $before = $said;
                $said = count($uses) + count($categories) + count($retention) + count($recipients) + count($transfers) + count($leaving) + count($items);

                if ($said === $before) {
                    throw new PiecesRefused($class, 'empty');
                }
            } catch (PiecesRefused $refused) {
                throw $refused;
            } catch (InvalidPolicyPieceException $exception) {
                // A piece the module could not even build: a text too long, markup, a key that is not a key
                throw new PiecesRefused($class, 'invalid', $exception::class, $exception->getMessage());
            } catch (Throwable $exception) {
                throw new PiecesRefused($class, 'build', $exception::class);
            }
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
}
