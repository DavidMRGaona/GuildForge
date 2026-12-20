<?php

declare(strict_types=1);

namespace App\Notifications\SystemErrors;

use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Application\SystemErrors\DTOs\SystemErrorNoticeDTO;
use App\Notifications\Support\LiteralMailLine;
use Closure;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * The daily summary of open server errors that happened again since the previous one (core#955), with
 * how many times. Lists up to SystemErrorRules::SUMMARY_LINES of them, the most repeated first.
 */
final class SystemErrorsSummaryNotification extends SystemErrorsNotification
{
    /**
     * @param  list<SystemErrorNoticeDTO>  $listed
     * @param  int  $errors  Errors that happened again, listed or not
     * @param  int  $times  Times they happened since the previous summary, all of them
     */
    public function __construct(
        public readonly array $listed,
        public readonly int $errors,
        public readonly int $times,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('system_errors.notices.summary.subject'))
            ->line(trans_choice('system_errors.notices.summary.body', $this->errors, ['count' => $this->errors, 'times' => $this->times]));

        foreach ($this->listed as $error) {
            $mail->line(LiteralMailLine::of(static fn (Closure $literal): string => trans_choice('system_errors.notices.summary.line', $error->times, [
                'error' => $literal(self::plainLine($error)),
                'times' => $error->times,
                'total' => $error->total,
            ])));
        }

        $more = $this->errors - count($this->listed);
        if ($more > 0) {
            $mail->line(trans_choice('system_errors.notices.summary.more', $more, ['count' => $more]));
        }

        return $mail->action(__('system_errors.notices.action'), url($this->path()));
    }

    public function toSiteNotification(object $notifiable): SiteNotificationDTO
    {
        return new SiteNotificationDTO(
            title: trans_choice('system_errors.notices.summary.site_title', $this->errors, ['count' => $this->errors]),
            url: $this->path(),
            body: trans_choice('system_errors.notices.summary.site_body', $this->times, ['times' => $this->times]),
            icon: self::ICON,
        );
    }
}
