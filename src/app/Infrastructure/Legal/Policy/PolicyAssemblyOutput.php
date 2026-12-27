<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Policy;

use App\Application\Legal\DTOs\PolicyAssemblyDTO;
use App\Application\Legal\DTOs\PolicyGapDTO;
use App\Application\Legal\DTOs\PolicyModuleTextDTO;
use App\Application\Legal\DTOs\UsageMeasurementDTO;
use App\Domain\Legal\Enums\PolicyGapReason;
use App\Domain\Legal\Enums\PolicyTextOrigin;
use Throwable;
use UnexpectedValueException;

/**
 * An assembled policy as one line of a command's output, to bring it back from the process that put it together
 * (core#1286). The line starts with a fixed word, because a module may print something of its own. Whatever does
 * not fit is no answer: half a policy is never taken for a whole one.
 *
 * @internal
 */
final class PolicyAssemblyOutput
{
    private const string PREFIX = 'privacy-policy-assembly:';

    public static function toLine(PolicyAssemblyDTO $assembly): string
    {
        return self::PREFIX.json_encode(self::toArray($assembly), JSON_THROW_ON_ERROR);
    }

    public static function fromOutput(string $output): ?PolicyAssemblyDTO
    {
        foreach (array_reverse(explode("\n", $output)) as $line) {
            $line = trim($line);

            if (str_starts_with($line, self::PREFIX)) {
                $data = json_decode(substr($line, strlen(self::PREFIX)), true);

                return is_array($data) ? self::fromArray($data) : null;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function toArray(PolicyAssemblyDTO $assembly): array
    {
        return [
            'html' => $assembly->html,
            'gaps' => array_map(static fn (PolicyGapDTO $gap): array => [
                'module' => $gap->module,
                'reason' => $gap->reason->value,
                'reserve' => $gap->reserveUsed,
                'cause' => $gap->cause,
                'class' => $gap->class,
                'kept' => $gap->keptTextUsed,
            ], $assembly->gaps),
            'reserves' => $assembly->reserveModules,
            'own' => $assembly->ownTextModules,
            'kept' => (object) $assembly->keptTextModules,
            'modules_read' => $assembly->modulesRead,
            'measurement_read' => $assembly->measurementRead,
            'language' => $assembly->language,
            'texts' => array_map(static fn (PolicyModuleTextDTO $text): array => [
                'module' => $text->module,
                'origin' => $text->origin->value,
                'version' => $text->version,
                'fingerprint' => $text->fingerprint,
            ], $assembly->moduleTexts),
            'core' => (object) $assembly->coreTexts,
            'usage' => (array) $assembly->usage,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function fromArray(array $data): ?PolicyAssemblyDTO
    {
        try {
            $kept = [];

            foreach ((array) ($data['kept'] ?? throw new UnexpectedValueException) as $module => $version) {
                $kept[(string) $module] = self::text($version);
            }

            $assembly = new PolicyAssemblyDTO(
                html: self::text($data['html'] ?? null),
                gaps: self::gaps($data['gaps'] ?? null),
                reserveModules: self::names($data['reserves'] ?? null),
                ownTextModules: self::names($data['own'] ?? null),
                modulesRead: self::flag($data['modules_read'] ?? null),
                language: self::text($data['language'] ?? null),
                measurementRead: self::flag($data['measurement_read'] ?? null),
                keptTextModules: $kept,
                moduleTexts: self::moduleTexts($data['texts'] ?? null),
                coreTexts: self::coreTexts($data['core'] ?? null),
                usage: self::usage($data['usage'] ?? null),
            );
        } catch (Throwable) {
            return null;
        }

        return trim($assembly->html) === '' ? null : $assembly;
    }

    /**
     * @return list<PolicyGapDTO>
     *
     * @throws Throwable when they are not what toArray() writes
     */
    public static function gaps(mixed $value): array
    {
        return array_map(static fn (array $gap): PolicyGapDTO => new PolicyGapDTO(
            self::text($gap['module'] ?? null),
            PolicyGapReason::from(self::text($gap['reason'] ?? null)),
            self::flag($gap['reserve'] ?? null),
            self::optionalText($gap['cause'] ?? null),
            self::optionalText($gap['class'] ?? null),
            self::flag($gap['kept'] ?? null),
        ), self::rows($value));
    }

    /**
     * @return list<PolicyModuleTextDTO>
     *
     * @throws Throwable when they are not what toArray() writes
     */
    public static function moduleTexts(mixed $value): array
    {
        return array_map(static fn (array $text): PolicyModuleTextDTO => new PolicyModuleTextDTO(
            self::text($text['module'] ?? null),
            PolicyTextOrigin::from(self::text($text['origin'] ?? null)),
            self::optionalText($text['version'] ?? null),
            self::text($text['fingerprint'] ?? null),
        ), self::rows($value));
    }

    /**
     * @return array<string, string>
     *
     * @throws Throwable when they are not what toArray() writes
     */
    public static function coreTexts(mixed $value): array
    {
        $texts = [];

        foreach ($value === null ? throw new UnexpectedValueException : (array) $value as $part => $fingerprint) {
            $texts[(string) $part] = self::text($fingerprint);
        }

        return $texts;
    }

    /**
     * @throws Throwable when it is not what toArray() writes
     */
    public static function usage(mixed $value): UsageMeasurementDTO
    {
        $value = is_array($value) ? $value : throw new UnexpectedValueException;

        return new UsageMeasurementDTO(
            self::flag($value['measured'] ?? null),
            self::flag($value['heatmaps'] ?? null),
            self::flag($value['errors'] ?? null),
            self::flag($value['panel'] ?? null),
        );
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : throw new UnexpectedValueException;
    }

    private static function optionalText(mixed $value): ?string
    {
        return $value === null ? null : self::text($value);
    }

    private static function flag(mixed $value): bool
    {
        return is_bool($value) ? $value : throw new UnexpectedValueException;
    }

    /**
     * @return list<string>
     */
    private static function names(mixed $value): array
    {
        return is_array($value) ? array_values(array_map(self::text(...), $value)) : throw new UnexpectedValueException;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function rows(mixed $value): array
    {
        if (! is_array($value)) {
            throw new UnexpectedValueException;
        }

        return array_values(array_map(static fn (mixed $row): array => is_array($row) ? $row : throw new UnexpectedValueException, $value));
    }
}
