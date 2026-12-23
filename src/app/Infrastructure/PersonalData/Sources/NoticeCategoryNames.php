<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;

/**
 * How the readable export names the categories of mails and notices (core#1080): as the person sees them
 * in their profile, or by their key when nobody offers them any more (their module is disabled or gone).
 */
final readonly class NoticeCategoryNames
{
    public function __construct(
        private MailCategoryRegistryInterface $categories,
    ) {}

    public function of(string $key): string
    {
        $category = $this->categories->find($key);

        if (! $category instanceof MailCategoryDTO) {
            return $key;
        }

        // A translation key, or plain text
        $label = __($category->label);

        return is_string($label) && trim($label) !== '' ? $label : $key;
    }

    /**
     * Fields named after categories. Two that share a name keep their key next to it, so neither hides the
     * other.
     *
     * @param  array<string, string>  $valuesByKey
     * @return array<string, string>
     */
    public function fields(array $valuesByKey): array
    {
        $fields = [];

        foreach ($valuesByKey as $key => $value) {
            $name = $this->of($key);
            $fields[isset($fields[$name]) ? $name.' ('.$key.')' : $name] = $value;
        }

        return $fields;
    }
}
