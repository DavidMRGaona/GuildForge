<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * The labels of the privacy policy that follow the data of the analytics tool set on «Analítica» (core#1306).
 * A legal text holds the token and the public page replaces it when it is shown, like the retention labels.
 * Each stands for whole sentences, so an empty datum takes its sentence away.
 */
enum UsageStatisticsLabel: string
{
    /** What is known of the tool: its name, where it is hosted and who serves it (up to three sentences) */
    case Tool = 'estadisticas_herramienta';

    /** An item of the recipients: the provider that serves the tool, only when there is one */
    case Recipient = 'estadisticas_proveedor';

    /** A paragraph of the transfers: only with a provider that may treat data outside the EEA */
    case Transfers = 'estadisticas_transferencias';

    /** How long the measurement data are kept, as a sentence */
    case Retention = 'estadisticas_conservacion';

    /** Every label as written (spaces and capitals allowed, like the retention labels); the group is the name */
    public const string PATTERN_SOURCE = '\{\{(?:\s|&nbsp;|<[^>]*>)*(estadisticas_[a-z_]+)(?:\s|&nbsp;|<[^>]*>)*\}\}';

    public const string PATTERN = '/\{\{(?:\s|&nbsp;|<[^>]*>)*(estadisticas_[a-z_]+)(?:\s|&nbsp;|<[^>]*>)*\}\}/i';

    public function token(): string
    {
        return '{{'.$this->value.'}}';
    }

    public static function fromName(string $name): ?self
    {
        return self::tryFrom(strtolower($name));
    }
}
