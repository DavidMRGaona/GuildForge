<?php

declare(strict_types=1);

namespace App\Filament\Pages\Settings;

use App\Application\Analytics\DTOs\AnalyticsInstallationDTO;
use App\Application\Analytics\DTOs\AnalyticsSettingsDTO;
use App\Application\Analytics\Services\AnalyticsConfigurationInterface;
use App\Application\Analytics\Services\AnalyticsSettingsServiceInterface;
use App\Domain\Analytics\ValueObjects\AnalyticsPathPattern;
use App\Domain\Analytics\ValueObjects\AnalyticsToolText;
use App\Filament\Clusters\SettingsCluster;
use App\Filament\Concerns\ChecksPermissions;
use App\Filament\Concerns\HasKnowledgeGuideAction;
use App\Infrastructure\Analytics\AnalyticsHeatmapRule;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Throwable;

/**
 * «Analítica» (core#942): whether this site measures its usage with Umami, the panel too, and
 * which pages carry a heatmap. Umami's address and websites stay in the environment: the
 * security policy opens to them, so nobody chooses from here a script every visit would load.
 *
 * @property Schema $form
 */
final class AnalyticsSettings extends Page implements HasForms
{
    use ChecksPermissions;
    use HasKnowledgeGuideAction;
    use InteractsWithForms;

    public const string PERMISSION = 'analytics.configure';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?int $navigationSort = 70;

    protected static ?string $slug = 'analitica';

    protected string $view = 'filament.pages.settings.analytics-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('filament.analytics_settings.navigation');
    }

    public function getTitle(): string
    {
        return __('filament.analytics_settings.title');
    }

    public static function canAccess(): bool
    {
        return self::userCan(self::PERMISSION);
    }

    public function mount(AnalyticsSettingsServiceInterface $settings): void
    {
        try {
            $current = $settings->current();
        } catch (Throwable) {
            $current = new AnalyticsSettingsDTO;
        }

        $this->form->fill([
            'enabled' => $current->enabled,
            'measure_panel' => $current->measurePanel,
            'capture_errors' => $current->captureErrors,
            'heatmap_paths' => implode("\n", $current->heatmapPaths ?? $this->defaultHeatmapPaths()),
            'tool_name' => $current->toolName,
            'tool_hosted_in' => $current->toolHostedIn,
            'tool_provider' => $current->toolProvider,
            'tool_provider_outside_eea' => $current->toolProviderOutsideEea,
            'retention_months' => $current->retentionMonths,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        $installation = $this->installation();

        return $schema
            ->components([
                Text::make($installation instanceof AnalyticsInstallationDTO
                    ? __('filament.analytics_settings.installed', ['host' => $installation->hostOrigin()])
                    : __('filament.analytics_settings.not_installed'))
                    ->color($installation instanceof AnalyticsInstallationDTO ? 'gray' : 'warning'),
                Toggle::make('enabled')
                    ->label(__('filament.analytics_settings.enabled'))
                    ->helperText(__('filament.analytics_settings.enabled_help')),
                Toggle::make('measure_panel')
                    ->label(__('filament.analytics_settings.measure_panel'))
                    ->helperText($installation?->panelWebsiteId === null
                        ? __('filament.analytics_settings.measure_panel_unavailable')
                        : __('filament.analytics_settings.measure_panel_help')),
                Toggle::make('capture_errors')
                    ->label(__('filament.analytics_settings.capture_errors'))
                    ->helperText(__('filament.analytics_settings.capture_errors_help')),
                Textarea::make('heatmap_paths')
                    ->label(__('filament.analytics_settings.heatmap_paths'))
                    ->helperText(__('filament.analytics_settings.heatmap_paths_help'))
                    ->rows(5)
                    ->maxLength(AnalyticsPathPattern::MAX_ITEMS * (AnalyticsPathPattern::MAX_LENGTH + 1))
                    // Filament evaluates a closure in rules(): this one hands it the validation rule
                    ->rules([$this->heatmapPathsRule(...)]),
                Section::make(__('filament.analytics_settings.tool.section'))
                    ->description(__('filament.analytics_settings.tool.description'))
                    ->schema([
                        TextInput::make('tool_name')
                            ->label(__('filament.analytics_settings.tool.name'))
                            ->helperText(__('filament.analytics_settings.tool.name_help'))
                            ->maxLength(AnalyticsToolText::MAX_LENGTH)
                            ->rules([$this->toolTextRule(...)]),
                        TextInput::make('tool_hosted_in')
                            ->label(__('filament.analytics_settings.tool.hosted_in'))
                            ->helperText(__('filament.analytics_settings.tool.hosted_in_help'))
                            ->maxLength(AnalyticsToolText::MAX_LENGTH)
                            ->rules([$this->toolTextRule(...)]),
                        TextInput::make('tool_provider')
                            ->label(__('filament.analytics_settings.tool.provider'))
                            ->helperText(__('filament.analytics_settings.tool.provider_help'))
                            ->maxLength(AnalyticsToolText::MAX_LENGTH)
                            ->rules([$this->toolTextRule(...)]),
                        Toggle::make('tool_provider_outside_eea')
                            ->label(__('filament.analytics_settings.tool.outside_eea'))
                            ->helperText(__('filament.analytics_settings.tool.outside_eea_help')),
                        TextInput::make('retention_months')
                            ->label(__('filament.analytics_settings.tool.retention_months'))
                            ->helperText(__('filament.analytics_settings.tool.retention_months_help'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(AnalyticsSettingsDTO::MAX_RETENTION_MONTHS)
                            ->default(AnalyticsSettingsDTO::DEFAULT_RETENTION_MONTHS)
                            ->required(),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(AnalyticsSettingsServiceInterface $settings): void
    {
        abort_unless(self::canAccess(), 403);

        $data = $this->form->getState();
        $lines = preg_split('/\R/', (string) ($data['heatmap_paths'] ?? '')) ?: [];

        $settings->save(new AnalyticsSettingsDTO(
            enabled: (bool) ($data['enabled'] ?? false),
            measurePanel: (bool) ($data['measure_panel'] ?? false),
            heatmapPaths: array_map(
                static fn (AnalyticsPathPattern $pattern): string => $pattern->toString(),
                AnalyticsPathPattern::listFrom(array_values(array_filter($lines, static fn (string $line): bool => trim($line) !== ''))),
            ),
            captureErrors: (bool) ($data['capture_errors'] ?? false),
            toolName: AnalyticsToolText::from(is_string($data['tool_name'] ?? null) ? $data['tool_name'] : null),
            toolHostedIn: AnalyticsToolText::from(is_string($data['tool_hosted_in'] ?? null) ? $data['tool_hosted_in'] : null),
            toolProvider: AnalyticsToolText::from(is_string($data['tool_provider'] ?? null) ? $data['tool_provider'] : null),
            toolProviderOutsideEea: (bool) ($data['tool_provider_outside_eea'] ?? false),
            retentionMonths: (int) ($data['retention_months'] ?? AnalyticsSettingsDTO::DEFAULT_RETENTION_MONTHS),
        ));

        Notification::make()
            ->title(__('filament.analytics_settings.saved'))
            ->success()
            ->send();
    }

    /**
     * @return list<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label(__('common.save'))
                ->submit('save'),
        ];
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return array_filter([$this->knowledgeGuideAction('core.panel.analytics')]);
    }

    /**
     * A datum of the tool is plain text on one line: no markup, no braces, no control characters.
     */
    private function toolTextRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! AnalyticsToolText::isValid($value)) {
                $fail(__('filament.analytics_settings.tool.invalid'));
            }
        };
    }

    /**
     * One path per line, each a plain path or a prefix, never a page that names somebody or
     * something secret (AnalyticsHeatmapRule): Umami's recorder keeps whole addresses.
     */
    private function heatmapPathsRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            $lines = array_values(array_filter(
                array_map(trim(...), preg_split('/\R/', is_string($value) ? $value : '') ?: []),
                static fn (string $line): bool => $line !== '',
            ));

            if (count($lines) > AnalyticsPathPattern::MAX_ITEMS) {
                $fail(__('filament.analytics_settings.too_many_paths', ['max' => AnalyticsPathPattern::MAX_ITEMS]));

                return;
            }

            $rule = app(AnalyticsHeatmapRule::class);
            foreach ($lines as $line) {
                $pattern = AnalyticsPathPattern::tryFrom($line);
                if (! $pattern instanceof AnalyticsPathPattern) {
                    $fail(__('filament.analytics_settings.invalid_path', ['path' => $line]));

                    return;
                }

                $refusal = $rule->refusal($pattern);
                if ($refusal !== null) {
                    $fail(__('filament.analytics_settings.refused_path.'.$refusal, ['path' => $line]));

                    return;
                }
            }
        };
    }

    private function installation(): ?AnalyticsInstallationDTO
    {
        try {
            return app(AnalyticsConfigurationInterface::class)->installation();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The installation's list (`UMAMI_HEATMAP_PATHS`), what is used until this page saves one.
     *
     * @return list<string>
     */
    private function defaultHeatmapPaths(): array
    {
        $value = config('analytics.heatmap_paths');

        return array_map(
            static fn (AnalyticsPathPattern $pattern): string => $pattern->toString(),
            AnalyticsPathPattern::listFrom(is_string($value) ? $value : ''),
        );
    }
}
