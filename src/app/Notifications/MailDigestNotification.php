<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Application\Mail\Contracts\IsMailDigest;
use App\Infrastructure\Mail\Digest\MailDigestNotDeliveredException;
use App\Notifications\Support\LiteralMailLine;
use Closure;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * One person's daily digest (core#333): the notices of the categories they chose to receive
 * once a day, grouped by category. Sent right away by MailDigestSender (never queued), so the
 * notices are deleted in the same step or kept for the next run.
 */
final class MailDigestNotification extends Notification implements IsMailDigest
{
    /**
     * @param  list<array{key: string, label: string, lines: list<array{time: string, text: string, url: string|null}>}>  $sections
     * @param  int  $total  Every notice of the digest, including those beyond the lines shown.
     */
    public function __construct(
        private readonly array $sections,
        private readonly int $total,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Laravel calls it once the channel has answered: no answer means no mail left.
     *
     * @throws MailDigestNotDeliveredException so that the notices wait for the next run
     */
    public function afterSending(object $notifiable, string $channel, mixed $response): void
    {
        if ($response === null) {
            throw MailDigestNotDeliveredException::stopped();
        }
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject(trans_choice('mail.digest.subject', $this->total, ['count' => $this->total]))
            ->line(__('mail.digest.intro'));

        $shown = 0;
        foreach ($this->sections as $section) {
            $message->line(LiteralMailLine::of(static fn (Closure $literal): string => '**'.$literal($section['label']).'**'));

            foreach ($section['lines'] as $line) {
                $shown++;
                $link = $line['url'] === null ? '' : ' · ['.__('mail.digest.open').']('.$this->markdownUrl($line['url']).')';
                $message->line(LiteralMailLine::of(static fn (Closure $literal): string => $line['time'].' · '.$literal($line['text']).$link));
            }
        }

        $hidden = $this->total - $shown;
        if ($hidden > 0) {
            $message->line(trans_choice('mail.digest.more', $hidden, ['count' => $hidden]));
        }

        return $message;
    }

    public function digestCategories(): array
    {
        return array_map(static fn (array $section): string => $section['key'], $this->sections);
    }

    /**
     * A link destination ends at the first space or unbalanced parenthesis.
     */
    private function markdownUrl(string $url): string
    {
        return str_replace([' ', '(', ')', '<', '>'], ['%20', '%28', '%29', '%3C', '%3E'], $url);
    }
}
