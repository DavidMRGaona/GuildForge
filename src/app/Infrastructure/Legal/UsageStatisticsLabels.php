<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal;

use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Domain\Legal\Enums\UsageStatisticsLabel;
use Throwable;

/**
 * Fills the data of the analytics tool in a legal text when it is shown (core#1306): the name, where it is
 * hosted and who serves it, the provider among those who receive the data, the international transfer and
 * how long the data are kept. Each label stands for a whole sentence (or a whole list item or paragraph, when
 * it is alone in it), so a datum that is empty, or that cannot be read, removes its sentence and never
 * leaves a gap or something invented. The texts of people are escaped; the sentences are those of
 * `lang/es/legal.php` (`retention.statistics`), part of the published text like the retention clauses.
 */
final readonly class UsageStatisticsLabels
{
    public function resolve(string $html): string
    {
        if (! str_contains(strtolower($html), 'estadisticas_')) {
            return $html;
        }

        $texts = null;

        // Alone in its list item or paragraph: the whole element goes when there is nothing to say
        $html = (string) preg_replace_callback('#<(li|p)>(?:\s|&nbsp;)*('.UsageStatisticsLabel::PATTERN_SOURCE.')(?:\s|&nbsp;)*</\1>\n?#i', function (array $match) use (&$texts): string {
            // Not one of ours: the element stays exactly as written
            if (! UsageStatisticsLabel::fromName($match[3]) instanceof UsageStatisticsLabel) {
                return $match[0];
            }

            $text = $this->text($match[3], $texts);

            return $text === '' ? '' : '<'.$match[1].'>'.$text.'</'.$match[1].">\n";
        }, $html);

        return (string) preg_replace_callback(UsageStatisticsLabel::PATTERN, function (array $match) use (&$texts): string {
            return $this->text($match[1], $texts);
        }, $html);
    }

    /**
     * @param  array<string, string>|null  $texts  worked out once per name
     */
    private function text(string $name, ?array &$texts): string
    {
        $label = UsageStatisticsLabel::fromName($name);

        // Not one of ours (a typo): left as it was written, so whoever reads the page sees it
        if (! $label instanceof UsageStatisticsLabel) {
            return '{{'.$name.'}}';
        }

        return $texts[$label->value] ??= $this->sentence($label);
    }

    private function sentence(UsageStatisticsLabel $label): string
    {
        try {
            $settings = resolve(AnalyticsSettingsServiceInterface::class)->current();

            return match ($label) {
                UsageStatisticsLabel::Tool => $this->tool($settings),
                UsageStatisticsLabel::Recipient => $this->withProvider($settings, 'recipient'),
                UsageStatisticsLabel::Transfers => $settings->toolProviderOutsideEea ? $this->withProvider($settings, 'transfers') : '',
                UsageStatisticsLabel::Retention => (string) __('legal.retention.statistics.retention', ['period' => trans_choice('legal.retention.statistics.months', $settings->retentionMonths, ['count' => $settings->retentionMonths])]),
            };
        } catch (Throwable) {
            // Whatever fails, the page keeps working and says nothing it cannot back
            return '';
        }
    }

    private function tool(AnalyticsSettingsDTO $settings): string
    {
        $sentences = [];

        if ($settings->toolName !== null) {
            $sentences[] = (string) __('legal.retention.statistics.tool_name', ['name' => e($settings->toolName)]);
        }

        if ($settings->toolHostedIn !== null) {
            $sentences[] = (string) __('legal.retention.statistics.tool_hosted_in'.($sentences === [] ? '_alone' : ''), ['place' => e($settings->toolHostedIn)]);
        }

        if ($settings->toolProvider !== null) {
            $sentences[] = (string) __('legal.retention.statistics.tool_provider'.($sentences === [] ? '_alone' : ''), ['provider' => e($settings->toolProvider)]);
        }

        return implode(' ', $sentences);
    }

    private function withProvider(AnalyticsSettingsDTO $settings, string $key): string
    {
        return $settings->toolProvider === null ? '' : (string) __('legal.retention.statistics.'.$key, ['provider' => e($settings->toolProvider)]);
    }
}
