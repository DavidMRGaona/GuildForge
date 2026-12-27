<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Application\PersonalData\Services\PersonalDataReaderInterface;

/**
 * The personal data sources by the name people read (core#1093). By their key when it cannot be told: the
 * module is gone, or a source that cannot be offered keeps every one from being described.
 */
final class PersonalDataSourceNames
{
    /** @var array<string, string>|null label of each source, by key */
    private ?array $labels = null;

    public function __construct(private readonly PersonalDataReaderInterface $reader) {}

    public function of(string $key): string
    {
        $this->labels ??= array_column($this->reader->describe()->sources, 'label', 'key');

        return $this->labels[$key] ?? $key;
    }

    /**
     * @param  list<string>  $keys
     */
    public function list(array $keys): string
    {
        return implode(', ', array_map($this->of(...), $keys));
    }
}
