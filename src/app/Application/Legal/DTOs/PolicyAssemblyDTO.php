<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Enums\PolicyGapReason;

/**
 * The privacy policy put together from what the modules say, the copies kept of what they said (core#1288)
 * and the core's reserves (core#1285), and, apart from the text, what is missing and why. The text keeps the
 * retention labels ({{plazo_*}}) and the data of the association ({{nombre}}…) as gaps, filled in when the
 * page is shown.
 */
final readonly class PolicyAssemblyDTO
{
    /** The only language the policy is assembled in: it rests on Spanish law, and who needs another language writes their own text */
    public const string LANGUAGE = 'es';

    /**
     * @param  list<PolicyGapDTO>  $gaps  sorted by module
     * @param  list<string>  $reserveModules  modules whose text is the core's reserve, sorted
     * @param  list<string>  $ownTextModules  modules whose text is their own, sorted
     * @param  bool  $modulesRead  false when the installed modules could not be read: nothing can be said to be complete
     * @param  string  $language  the language of the text (`es`), for the page that shows it to say so (`lang="es"`)
     * @param  bool  $measurementRead  false when it could not be read whether the site measures its use: the section of statistics is then written, and nothing can be said to be complete
     * @param  list<PolicyModuleTextDTO>  $moduleTexts  every module with something to say, sorted: where its text comes from, its version and its fingerprint (core#1286)
     * @param  array<string, string>  $keptTextModules  modules whose text is the copy kept of what they said => the version that said it, sorted by module (core#1288)
     * @param  array<string, string>  $coreTexts  the parts of the core's own text in this policy => the fingerprint of each (core#1287)
     * @param  UsageMeasurementDTO  $usage  what it says the site measures of its use (core#1287)
     */
    public function __construct(
        public string $html,
        public array $gaps,
        public array $reserveModules,
        public array $ownTextModules,
        public bool $modulesRead = true,
        public string $language = self::LANGUAGE,
        public bool $measurementRead = true,
        public array $keptTextModules = [],
        public array $moduleTexts = [],
        public array $coreTexts = [],
        public UsageMeasurementDTO $usage = new UsageMeasurementDTO,
    ) {}

    /**
     * Of what a person is shown before applying it: the text and what is missing from it. Another one means that what
     * they looked at is not what would be applied.
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([
            $this->html,
            array_map(static fn (PolicyGapDTO $gap): array => [$gap->module, $gap->reason->value, $gap->reserveUsed, $gap->keptTextUsed], $this->gaps),
            $this->modulesRead,
            $this->measurementRead,
        ]));
    }

    /**
     * Complete means every module that may keep data about people is in the text, and every one of them could
     * be read as it is (a module whose pieces are refused or not loaded stands in with its copy or its reserve
     * at best).
     */
    public function isComplete(): bool
    {
        return $this->gaps === [] && $this->modulesRead && $this->measurementRead;
    }

    /**
     * @return list<PolicyGapDTO> the modules about which nothing is said
     */
    public function withoutText(): array
    {
        return array_values(array_filter($this->gaps, static fn (PolicyGapDTO $gap): bool => $gap->reason === PolicyGapReason::NoText));
    }
}
