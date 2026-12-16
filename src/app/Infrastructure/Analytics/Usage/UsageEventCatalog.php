<?php

declare(strict_types=1);

namespace App\Infrastructure\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Domain\Analytics\Enums\UsagePropertyType;
use App\Domain\Analytics\UsageEventRule;
use App\Domain\Analytics\ValueObjects\UsageEventName;
use App\Infrastructure\Support\DailyWarnings;
use BackedEnum;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\Cache as CacheFacade;

/**
 * The usage events declared by the core and the modules (core#943). Definitions are plain data,
 * checked once when first asked for: an invalid one, one of another owner or a name declared
 * twice (both copies) is left out, warned once a day by module and reason, never by its label.
 * The panel's automatic events (`panel.<resource>.<verb>`) are declared here by the core.
 */
final class UsageEventCatalog implements UsageEventCatalogInterface
{
    public const string WARNING_PREFIX = 'analytics:warned:';

    /** The verbs of the panel's automatic events */
    public const array PANEL_VERBS = ['created', 'updated', 'deleted', 'restored', 'action'];

    private const int MAX_LABEL_LENGTH = 200;

    /** @var list<array{definition: mixed, module: ?string}> */
    private array $registered = [];

    /** @var array<string, UsageEventDefinitionDTO>|null */
    private ?array $resolved = null;

    private readonly DailyWarnings $warnings;

    public function __construct()
    {
        $this->warnings = new DailyWarnings(self::WARNING_PREFIX, static fn (): Cache => CacheFacade::store());
    }

    public function registerMany(array $definitions, ?string $module = null): void
    {
        foreach ($definitions as $definition) {
            $this->registered[] = ['definition' => $definition, 'module' => $module];
        }

        $this->resolved = null;
    }

    public function find(string $name): ?UsageEventDefinitionDTO
    {
        return $this->resolve()[$name] ?? $this->panelDefinition($name);
    }

    public function all(): array
    {
        return $this->resolve();
    }

    public function clean(UsageEventDefinitionDTO $definition, array $properties): array
    {
        $clean = [];

        foreach ($definition->properties as $key => $property) {
            if (! array_key_exists($key, $properties)) {
                continue;
            }

            $value = $this->valueOf($property, $properties[$key]);
            if ($value !== null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    public function forBrowser(): array
    {
        $browser = [];

        foreach ($this->resolve() as $name => $definition) {
            if ($definition->source->allowsBrowser()) {
                $browser[$name] = array_map(
                    static fn (UsagePropertyDTO $property): array => $property->toBrowser(),
                    $definition->properties,
                );
            }
        }

        return $browser;
    }

    /**
     * The value a property may leave with, null when it does not fit.
     */
    private function valueOf(UsagePropertyDTO $property, mixed $value): string|bool|null
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        return match ($property->type) {
            UsagePropertyType::Choice => is_string($value) && in_array($value, $property->choices, true) ? $value : null,
            UsagePropertyType::Bucket => match (true) {
                is_int($value) => UsageEventRule::bucketOf($value),
                is_string($value) && in_array($value, UsageEventRule::BUCKETS, true) => $value,
                default => null,
            },
            UsagePropertyType::Boolean => is_bool($value) ? $value : null,
            UsagePropertyType::Text => is_string($value) && ($text = UsageEventRule::shortText($value, $property->maxLength)) !== '' && UsageEventRule::isSafeText($text) ? $text : null,
            UsagePropertyType::Key => is_string($value) && UsageEventRule::isKey($value) ? $value : null,
        };
    }

    /**
     * @return array<string, UsageEventDefinitionDTO>
     */
    private function resolve(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        $valid = [];
        $owners = [];
        $duplicated = [];

        foreach ($this->registered as ['definition' => $definition, 'module' => $module]) {
            if (! $definition instanceof UsageEventDefinitionDTO) {
                $this->warnings->warn('catalog|'.($module ?? 'core').'|not_a_definition', 'A usage event definition was left out of the catalogue.', [
                    'module' => $module ?? 'core',
                    'reason' => 'not_a_definition',
                    'name' => null,
                ]);

                continue;
            }

            $reason = $this->refusal($definition, $module);
            if ($reason !== null) {
                $this->warn($definition, $module, $reason);

                continue;
            }

            if (isset($valid[$definition->name])) {
                $duplicated[$definition->name] = $owners[$definition->name];
                $this->warn($definition, $module, 'duplicated');

                continue;
            }

            $valid[$definition->name] = $definition;
            $owners[$definition->name] = $module;
        }

        foreach (array_keys($duplicated) as $name) {
            unset($valid[$name]);
        }

        return $this->resolved = $valid;
    }

    /**
     * Why a definition would be left out (`invalid_name`, `foreign`, `invalid_label`,
     * `too_many_properties`, `invalid_property_key`, `invalid_property`, `core_only_property`,
     * `invalid_choices`), null when it is valid. Duplicates are found only across the catalogue.
     */
    public function refusal(UsageEventDefinitionDTO $definition, ?string $module): ?string
    {
        $name = UsageEventName::tryFrom($definition->name);
        if (! $name instanceof UsageEventName) {
            return 'invalid_name';
        }

        if ($name->owner !== ($module ?? UsageEventRule::CORE_OWNER) || $name->isPanel()) {
            return 'foreign';
        }

        $label = trim($definition->label);
        if ($label === '' || mb_strlen($label) > self::MAX_LABEL_LENGTH) {
            return 'invalid_label';
        }

        if (count($definition->properties) > UsageEventRule::MAX_PROPERTIES) {
            return 'too_many_properties';
        }

        // Whatever a module put there, whatever the DTO says
        /** @var array<array-key, mixed> $properties */
        $properties = $definition->properties;
        foreach ($properties as $key => $property) {
            if (! is_string($key) || ! UsageEventRule::isPropertyKey($key) || in_array($key, UsageEventRule::AUTOMATIC_PROPERTIES, true)) {
                return 'invalid_property_key';
            }

            if (! $property instanceof UsagePropertyDTO) {
                return 'invalid_property';
            }

            if ($property->type->isCoreOnly() && $module !== null) {
                return 'core_only_property';
            }

            if ($property->type === UsagePropertyType::Choice && ! $this->validChoices($property->choices)) {
                return 'invalid_choices';
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $choices
     */
    private function validChoices(array $choices): bool
    {
        if ($choices === [] || count($choices) > UsageEventRule::MAX_CHOICES || count(array_unique($choices)) !== count($choices)) {
            return false;
        }

        return array_all($choices, fn ($choice) => UsageEventRule::isChoice($choice));
    }

    private function panelDefinition(string $name): ?UsageEventDefinitionDTO
    {
        $parsed = UsageEventName::tryFrom($name);
        if (! $parsed instanceof UsageEventName || ! $parsed->isPanel() || ! in_array($parsed->verb, self::PANEL_VERBS, true)) {
            return null;
        }

        return new UsageEventDefinitionDTO($name, 'Panel', [
            'resource' => UsagePropertyDTO::key(),
            'action' => UsagePropertyDTO::key(),
        ]);
    }

    private function warn(UsageEventDefinitionDTO $definition, ?string $module, string $reason): void
    {
        // The name only when it is one: anything else may be whatever a module put there
        $name = UsageEventName::tryFrom($definition->name)?->value;

        $this->warnings->warn(
            'catalog|'.($module ?? 'core').'|'.$reason.'|'.($name ?? sha1($definition->name)),
            'A usage event definition was left out of the catalogue.',
            ['module' => $module ?? 'core', 'reason' => $reason, 'name' => $name],
        );
    }
}
