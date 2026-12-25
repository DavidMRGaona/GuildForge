<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Kept;

use App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface;
use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use UnexpectedValueException;

/**
 * What a module said, as it is stored (core#1288). Read back it is one more PrivacyPolicyPiecesInterface, so
 * PiecesBuilder checks it with the very rules of a module's own class, and there is no second set of rules to
 * keep in step. Here only the shape is checked: anything that does not fit throws.
 *
 * @internal
 */
final readonly class StoredPieces implements PrivacyPolicyPiecesInterface
{
    /**
     * Raised when the shape changes, and then decode() goes on reading every earlier one: nobody can ask an
     * uninstalled module again, so a copy that stops being readable is lost.
     */
    private const int FORMAT = 1;

    private const array SECTIONS = ['uses', 'categories', 'retention', 'recipients', 'transfers', 'leaving', 'listItems'];

    /**
     * @param  array<string, list<array<mixed>>>  $sections
     */
    private function __construct(private array $sections) {}

    public static function encode(PolicyPiecesDTO $pieces): string
    {
        $lines = static fn (array $lines): array => array_map(static fn (PolicyLineDTO $line): array => ['text' => $line->text, 'order' => $line->order], $lines);

        return json_encode([
            'format' => self::FORMAT,
            'uses' => array_map(static fn (PolicyUseDTO $use): array => [
                'key' => $use->key,
                'title' => $use->title,
                'data' => $use->data,
                'legalBasis' => $use->legalBasis,
                'legalBases' => array_map(static fn (PersonalDataLegalBasis $basis): string => $basis->value, $use->legalBases),
                'mandatory' => $use->mandatory,
                'retention' => $use->retention,
                'order' => $use->order,
            ], $pieces->uses),
            'categories' => array_map(static fn (PolicyCategoryDTO $category): array => ['label' => $category->label, 'text' => $category->text, 'order' => $category->order], $pieces->categories),
            'retention' => $lines($pieces->retention),
            'recipients' => $lines($pieces->recipients),
            'transfers' => $lines($pieces->transfers),
            'leaving' => $lines($pieces->leaving),
            'listItems' => array_map(static fn (PolicyListItemDTO $item): array => ['slot' => $item->slot->value, 'text' => $item->text, 'order' => $item->order], $pieces->listItems),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function decode(string $json): self
    {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT) {
            throw new UnexpectedValueException('Not a format this core reads.');
        }

        $sections = [];

        foreach (self::SECTIONS as $section) {
            $rows = $data[$section] ?? null;

            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new UnexpectedValueException('A section is missing or is not a list.');
            }

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    throw new UnexpectedValueException('A piece is not an object.');
                }

                $sections[$section][] = $row;
            }
        }

        // Nothing at all is never kept, so nobody wrote this: taken as it is, the module would look described
        if ($sections === []) {
            throw new UnexpectedValueException('There is nothing in it.');
        }

        return new self($sections);
    }

    public function uses(): array
    {
        return $this->map('uses', static function (array $row): PolicyUseDTO {
            $bases = $row['legalBases'] ?? null;

            if (! is_array($bases)) {
                throw new UnexpectedValueException('The legal bases are not a list.');
            }

            return new PolicyUseDTO(
                key: self::text($row, 'key'),
                title: self::text($row, 'title'),
                data: self::text($row, 'data'),
                legalBasis: self::text($row, 'legalBasis'),
                legalBases: array_values(array_map(static fn (mixed $basis): PersonalDataLegalBasis => PersonalDataLegalBasis::from(is_string($basis) ? $basis : ''), $bases)),
                mandatory: self::text($row, 'mandatory'),
                retention: self::text($row, 'retention'),
                order: self::order($row),
            );
        });
    }

    public function categories(): array
    {
        return $this->map('categories', static fn (array $row): PolicyCategoryDTO => new PolicyCategoryDTO(self::text($row, 'label'), self::text($row, 'text'), self::order($row)));
    }

    public function retention(): array
    {
        return $this->lines('retention');
    }

    public function recipients(): array
    {
        return $this->lines('recipients');
    }

    public function transfers(): array
    {
        return $this->lines('transfers');
    }

    public function leaving(): array
    {
        return $this->lines('leaving');
    }

    public function listItems(): array
    {
        return $this->map('listItems', static fn (array $row): PolicyListItemDTO => new PolicyListItemDTO(PolicyListSlot::from(self::text($row, 'slot')), self::text($row, 'text'), self::order($row)));
    }

    /**
     * @return list<PolicyLineDTO>
     */
    private function lines(string $section): array
    {
        return $this->map($section, static fn (array $row): PolicyLineDTO => new PolicyLineDTO(self::text($row, 'text'), self::order($row)));
    }

    /**
     * @template T of object
     *
     * @param  callable(array<mixed>): T  $build
     * @return list<T>
     */
    private function map(string $section, callable $build): array
    {
        return array_map($build, $this->sections[$section] ?? []);
    }

    /**
     * @param  array<mixed>  $row
     */
    private static function text(array $row, string $field): string
    {
        $value = $row[$field] ?? null;

        return is_string($value) ? $value : throw new UnexpectedValueException('A text is missing.');
    }

    /**
     * @param  array<mixed>  $row
     */
    private static function order(array $row): int
    {
        $value = $row['order'] ?? null;

        return is_int($value) ? $value : throw new UnexpectedValueException('An order is not a number.');
    }
}
