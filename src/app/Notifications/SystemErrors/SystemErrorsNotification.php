<?php

declare(strict_types=1);

namespace App\Notifications\SystemErrors;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SystemErrors\DTOs\SystemErrorNoticeDTO;
use App\Application\SystemErrors\Services\SystemErrorsInterface;
use App\Filament\Pages\SystemErrorsPage;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Notifications\Support\LiteralMailLine;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Notices about server errors (core#955), to whoever holds SystemErrorsInterface::PERMISSION, checked
 * again when delivered. They name an error by class, module, file and line only, never by its message,
 * and link to the panel's «Errores» page.
 */
abstract class SystemErrorsNotification extends Notification implements HasMailCategory, HasSiteNotification, ShouldQueue
{
    use Queueable;

    public const string ICON = 'triangle-alert';

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        return app(AuthorizationServiceInterface::class)->can($notifiable, SystemErrorsInterface::PERMISSION);
    }

    public function mailCategory(): string
    {
        return CoreMailCategories::SYSTEM_ERRORS;
    }

    protected function path(): string
    {
        return SystemErrorsPage::getUrl(isAbsolute: false);
    }

    /** «Class · module · file:line» as text in a Markdown mail: file names hold underscores */
    protected static function mailLine(SystemErrorNoticeDTO $error): string|LiteralMailLine
    {
        return LiteralMailLine::of(static fn (Closure $literal): string => $literal(self::plainLine($error)));
    }

    protected static function plainLine(SystemErrorNoticeDTO $error): string
    {
        $line = __('system_errors.notices.line', [
            'class' => $error->exceptionClass,
            'module' => $error->module,
            'file' => $error->file,
            'line' => $error->line,
        ]);

        return $error->originFile === null ? $line : __('system_errors.notices.line_with_origin', [
            'error' => $line,
            'file' => $error->originFile,
            'line' => (int) $error->originLine,
        ]);
    }

    protected static function shortClass(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }
}
