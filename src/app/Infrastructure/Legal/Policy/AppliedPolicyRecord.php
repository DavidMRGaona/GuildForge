<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyModuleTextDTO;
use App\Application\Legal\DTOs\UsageMeasurementDTO;
use DateTimeImmutable;
use DateTimeInterface;
use Throwable;

/**
 * What the applied policy was made of and when (core#1286): the modules with something to say, where their text came
 * from, of which version, its fingerprint, and what was missing. No text and nobody's name. It is there to tell later
 * what changed since, module by module (core#1287).
 */
final class AppliedPolicyRecord
{
    private const int FORMAT = 2;

    /**
     * @param  array<string, string>  $names  module => the name people read, for when it is not there to say it
     */
    public static function encode(PolicyAssemblyDTO $assembly, DateTimeInterface $appliedAt, array $names = []): string
    {
        $data = PolicyAssemblyOutput::toArray($assembly);

        return json_encode([
            'format' => self::FORMAT,
            'applied_at' => $appliedAt->format(DateTimeInterface::ATOM),
            'texts' => $data['texts'],
            'names' => (object) $names,
            'gaps' => $data['gaps'],
            'measurement_read' => $assembly->measurementRead,
            'core' => $data['core'],
            'usage' => $data['usage'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<string, string> module => the name people read when it was applied
     */
    public static function names(?string $record): array
    {
        $data = json_decode((string) $record, true);
        $names = is_array($data) && is_array($data['names'] ?? null) ? $data['names'] : [];

        return array_filter($names, is_string(...));
    }

    /**
     * Null when there is none or it cannot be read: the applied text stands all the same.
     */
    public static function appliedAt(?string $record): ?DateTimeImmutable
    {
        try {
            $data = json_decode((string) $record, true, flags: JSON_THROW_ON_ERROR);

            return is_array($data) && is_string($data['applied_at'] ?? null) ? new DateTimeImmutable($data['applied_at']) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The pieces it was made of: the modules by name, the parts of the core's text and what it says is measured. Null
     * when any of it is not noted (one applied before core#1287) or cannot be read: half of it would tell changes that
     * nobody can be sure of.
     *
     * @return array{texts: array<string, PolicyModuleTextDTO>, core: non-empty-array<string, string>, usage: UsageMeasurementDTO}|null
     */
    public static function madeOf(?string $record): ?array
    {
        try {
            $data = json_decode((string) $record, true, flags: JSON_THROW_ON_ERROR);
            $data = is_array($data) ? $data : [];
            $core = PolicyAssemblyOutput::coreTexts($data['core'] ?? null);

            return $core === [] ? null : [
                'texts' => array_column(PolicyAssemblyOutput::moduleTexts($data['texts'] ?? null), null, 'module'),
                'core' => $core,
                'usage' => PolicyAssemblyOutput::usage($data['usage'] ?? null),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * What was missing from the applied policy, and whether it could be read if the site measures its use. Null when
     * there is no record or it cannot be read: then nobody knows.
     *
     * @return array{gaps: list<PolicyGapDTO>, measurementRead: bool}|null
     */
    public static function missing(?string $record): ?array
    {
        try {
            $data = json_decode((string) $record, true, flags: JSON_THROW_ON_ERROR);

            return is_array($data) && is_bool($data['measurement_read'] ?? null)
                ? ['gaps' => PolicyAssemblyOutput::gaps($data['gaps'] ?? null), 'measurementRead' => $data['measurement_read']]
                : null;
        } catch (Throwable) {
            return null;
        }
    }
}
