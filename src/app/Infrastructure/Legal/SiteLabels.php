<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal;

use App\Application\Cookies\DTOs\DeclaredCookieDTO;
use App\Application\Legal\Services\SiteLabelsInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Security\Services\ContentSecurityPolicySourcesInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Cookies\Enums\BrowserStorageKind;
use App\Domain\Cookies\Enums\CookieType;
use App\Domain\Legal\Enums\SiteLabel;
use App\Domain\Legal\Text\PolicyEnumeration;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Modules\Repositories\ModuleRepositoryInterface;
use App\Domain\Modules\ValueObjects\ModuleName;
use App\Domain\Modules\ValueObjects\ModuleVersion;
use App\Infrastructure\Cookies\BrowserList;
use App\Infrastructure\Cookies\BrowserListUnavailableException;
use App\Infrastructure\Cookies\ConsentModule;
use App\Infrastructure\Support\DailyWarnings;
use App\Modules\ModuleLoader;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Throwable;

/**
 * See SiteLabelsInterface. Everything is asked for on each call and only when the text holds the label, so
 * a page without it never depends on the modules.
 */
final readonly class SiteLabels implements SiteLabelsInterface
{
    public const string WARNING_PREFIX = 'site_labels:warned:';

    /** Modules whose messages can be reported from the message itself, and how the sentence names them */
    private const array REPORTS_FROM_MODULES = [self::FORUM];

    /** The module and its first version that tells the author why the moderation took something away */
    private const string FORUM = 'forum';

    private const string FORUM_TELLS_REASONS_SINCE = '2.5.0';

    private DailyWarnings $warnings;

    public function __construct(
        private Container $container,
        private BrowserList $list,
    ) {
        $this->warnings = new DailyWarnings(self::WARNING_PREFIX, fn (): Cache => $this->container->make(Cache::class));
    }

    public function resolve(string $html): string
    {
        $texts = [];
        $fill = function (array $match) use (&$texts): string {
            $label = SiteLabel::fromName($match[1]);

            // Another label, or a typo: left as it was written
            return $label instanceof SiteLabel ? $texts[$label->value] ??= $this->html($label) : $match[0];
        };

        // A table cannot go inside a paragraph or a heading: it comes right after the one that holds its
        // label, which goes when nothing else is in it, whatever format surrounds the label
        $html = preg_replace_callback('/<(p|h[1-6])\b[^>]*>(?:(?!<\/?\1\b).)*<\/\1>/is', static function (array $match) use ($fill): string {
            $blocks = '';
            $rest = preg_replace_callback(SiteLabel::PATTERN, static function (array $label) use ($fill, &$blocks): string {
                if (SiteLabel::fromName($label[1])?->isBlock() !== true) {
                    return $label[0];
                }

                $blocks .= $fill($label);

                return '';
            }, $match[0]) ?? $match[0];

            if ($blocks === '') {
                return $match[0];
            }

            $isBlank = trim(str_replace(['&nbsp;', "\u{00A0}"], ' ', strip_tags($rest))) === '';

            return ($isBlank ? '' : $rest).$blocks;
        }, $html) ?? $html;

        return preg_replace_callback(SiteLabel::PATTERN, $fill, $html) ?? $html;
    }

    private function html(SiteLabel $label): string
    {
        try {
            return match ($label) {
                SiteLabel::Cookies => $this->cookies(),
                SiteLabel::BrowserStorage => $this->browserStorage(),
                SiteLabel::EmbeddedContent => $this->embeddedContent(),
                SiteLabel::ChangeCookies => $this->changeCookies(),
                SiteLabel::ReportContent => $this->reportContent(),
                SiteLabel::DecisionReasons => $this->decisionReasons(),
            };
        } catch (Throwable $exception) {
            LabelFailures::note();
            $this->warn($label, $exception);
            $text = e((string) __('cookies.unavailable.'.$label->value));

            return $label->isBlock() ? '<p>'.$text.'</p>' : $text;
        }
    }

    private function cookies(): string
    {
        return $this->table(['name', 'type', 'purpose', 'duration'], array_map(fn (DeclaredCookieDTO $cookie): array => [
            $cookie->name,
            $this->type($cookie),
            $cookie->purpose,
            $cookie->duration ?? (string) __('cookies.duration.unknown'),
        ], $this->list->cookies()));
    }

    private function browserStorage(): string
    {
        $rows = [];

        foreach ($this->list->storage() as $storage) {
            $rows[] = [$storage->name, $storage->purpose, $storage->duration ?? (string) match ($storage->kind) {
                BrowserStorageKind::Local => __('cookies.duration.browser_data_cleared'),
                BrowserStorageKind::Session => __('cookies.duration.tab_closed'),
            }];
        }

        return $this->table(['name', 'purpose', 'duration'], $rows);
    }

    /**
     * «Necesaria (propia)». A category the core does not know says only whose the cookie is.
     */
    private function type(DeclaredCookieDTO $cookie): string
    {
        $owner = $cookie->type === CookieType::ThirdParty
            ? (string) __('cookies.owner.third_party', ['provider' => $cookie->provider])
            : (string) __('cookies.owner.first_party');
        $category = 'cookies.category.'.$cookie->categorySlug;

        return Lang::has($category) ? __($category).' ('.$owner.')' : ucfirst($owner);
    }

    /**
     * The map of «Nosotros», drawn only with a location, and the origins the page's security policy lets in
     * frames: a service that is not here cannot load at all.
     */
    private function embeddedContent(): string
    {
        $hosts = array_map(
            static fn (string $origin): string => (string) parse_url($origin, PHP_URL_HOST),
            $this->container->make(ContentSecurityPolicySourcesInterface::class)->frameOrigins(),
        );

        $sentences = $hosts === []
            ? [(string) __('cookies.embedded.none')]
            : [(string) __('cookies.embedded.some', ['services' => PolicyEnumeration::join($hosts)])];

        if ($this->container->make(SettingsServiceInterface::class)->getLocationSettings()->isSet()) {
            array_unshift($sentences, (string) __('cookies.embedded.map'));
        }

        return e(implode(' ', $sentences));
    }

    /**
     * The module that asks for the choice names the page that opens it again `<module>.preferences`.
     */
    private function changeCookies(): string
    {
        $module = $this->container->make(ConsentModule::class)->name();

        if ($module === null) {
            return e((string) __('cookies.change.without_banner'));
        }

        $route = $module.'.preferences';

        return Route::has($route)
            ? e((string) __('cookies.change.with_link')).' <a href="'.e(route($route, absolute: false)).'">'.e((string) __('cookies.change.link')).'</a>.'
            : e((string) __('cookies.change.with_banner'));
    }

    private function reportContent(): string
    {
        $places = [];

        foreach ($this->container->make(ModuleLoader::class)->loadedModules() as $module) {
            if (in_array($module, self::REPORTS_FROM_MODULES, true)) {
                $places[] = (string) __('cookies.report.'.$module);
            }
        }

        if ($this->container->make(MessagingSettingsServiceInterface::class)->openTo() !== MessagingOpenTo::Off) {
            $places[] = (string) __('cookies.report.messages');
        }

        return $places === [] ? '' : e((string) __('cookies.report.from_the_message', ['places' => PolicyEnumeration::join($places)]));
    }

    /**
     * What the site really tells (core#1317, and the forum since its own notices). When nobody can say whether the forum
     * is here, or which one, the sentence leaves it out: it never promises more than what is done.
     */
    private function decisionReasons(): string
    {
        $forum = false;

        try {
            $forum = $this->forumTellsReasons();
        } catch (Throwable $exception) {
            LabelFailures::note();
            $this->warn(SiteLabel::DecisionReasons, $exception);
        }

        return e(__('cookies.reasons.'.($forum ? 'with_forum' : 'without_forum')).' '.__('cookies.reasons.account'));
    }

    private function forumTellsReasons(): bool
    {
        if (! in_array(self::FORUM, $this->container->make(ModuleLoader::class)->loadedModules(), true)) {
            return false;
        }

        $forum = $this->container->make(ModuleRepositoryInterface::class)->findByName(new ModuleName(self::FORUM))
            ?? throw new RuntimeException('The forum runs and its version is not known.');

        return $forum->version()->isGreaterThanOrEqual(ModuleVersion::fromString(self::FORUM_TELLS_REASONS_SINCE));
    }

    /**
     * @param  list<string>  $columns
     * @param  list<list<string>>  $rows
     */
    private function table(array $columns, array $rows): string
    {
        $head = implode('', array_map(static fn (string $column): string => '<th>'.e((string) __('cookies.columns.'.$column)).'</th>', $columns));
        $body = implode('', array_map(
            static fn (array $row): string => '<tr>'.implode('', array_map(static fn (string $cell): string => '<td>'.e($cell).'</td>', $row)).'</tr>',
            $rows,
        ));

        return '<table><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody></table>';
    }

    private function warn(SiteLabel $label, Throwable $exception): void
    {
        $context = $exception instanceof BrowserListUnavailableException
            ? ['reason' => $exception->reason, 'modules' => $exception->modules, 'exception' => $exception->exceptionClass]
            : ['reason' => 'failed', 'exception' => $exception::class];

        // Never the message of an exception: a module's text may carry anything
        $this->warnings->warn(
            $label->value.'|'.$context['reason'],
            'A label of the legal pages could not be worked out, so the page shows a sentence instead.',
            ['label' => $label->value] + array_filter($context),
        );
    }
}
