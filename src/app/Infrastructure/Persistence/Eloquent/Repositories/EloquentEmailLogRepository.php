<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Repositories;

use App\Domain\Mail\Entities\EmailLog;
use App\Domain\Mail\Enums\EmailStatus;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use App\Domain\Mail\ValueObjects\EmailLogId;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final readonly class EloquentEmailLogRepository implements EmailLogRepositoryInterface
{
    public function save(EmailLog $emailLog): void
    {
        EmailLogModel::query()->updateOrCreate(
            ['id' => $emailLog->id()->value],
            $this->toArray($emailLog),
        );
    }

    /**
     * @return Collection<int, EmailLog>
     */
    public function findByDateRange(\DateTimeInterface $from, \DateTimeInterface $to): Collection
    {
        return EmailLogModel::query()
            ->where('created_at', '>=', $from)
            ->where('created_at', '<=', $to)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (EmailLogModel $model): EmailLog => $this->toDomain($model));
    }

    public function countByStatusSince(EmailStatus $status, \DateTimeInterface $since): int
    {
        return EmailLogModel::query()
            ->where('status', $status)
            ->where('created_at', '>=', $since)
            ->count();
    }

    public function countTakenByProviderSince(\DateTimeInterface $since): int
    {
        return EmailLogModel::query()
            ->whereIn('status', EmailStatus::takenByProvider())
            ->where('created_at', '>=', $since)
            ->count();
    }

    /**
     * @return Collection<int, EmailLog>
     */
    public function getRecentFailed(int $limit = 10): Collection
    {
        return EmailLogModel::query()
            ->where('status', EmailStatus::Failed)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (EmailLogModel $model): EmailLog => $this->toDomain($model));
    }

    public function updateStatusByMessageId(string $messageId, EmailStatus $status, array $recipients, ?string $errorMessage = null): void
    {
        $logs = EmailLogModel::query()->where('message_id', $messageId)->get(['id', 'recipient']);
        $named = array_map(mb_strtolower(...), $recipients);

        if ($logs->count() > 1) {
            $logs = $logs->filter(static fn (EmailLogModel $log): bool => in_array(mb_strtolower($log->recipient), $named, true));
        }

        EmailLogModel::query()
            ->whereKey($logs->modelKeys())
            // Erased since it was read: nothing more is told about it
            ->where('message_id', $messageId)
            ->when($status !== EmailStatus::Complained, static fn (Builder $query): Builder => $query->where('status', '!=', EmailStatus::Complained))
            ->when($status === EmailStatus::Failed, static fn (Builder $query): Builder => $query->where('status', '!=', EmailStatus::Bounced))
            ->update(['status' => $status->value, ...($errorMessage === null ? [] : ['error_message' => $errorMessage])]);
    }

    private function toDomain(EmailLogModel $model): EmailLog
    {
        return new EmailLog(
            id: new EmailLogId($model->id),
            recipient: $model->recipient,
            sender: $model->sender,
            subject: $model->subject,
            mailer: $model->mailer,
            status: $model->status,
            errorMessage: $model->error_message,
            messageId: $model->message_id,
            sentAt: $model->sent_at !== null
                ? new DateTimeImmutable($model->sent_at->toDateTimeString())
                : null,
            createdAt: $model->created_at !== null
                ? new DateTimeImmutable($model->created_at->toDateTimeString())
                : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(EmailLog $emailLog): array
    {
        return [
            'id' => $emailLog->id()->value,
            'recipient' => $emailLog->recipient(),
            'sender' => $emailLog->sender(),
            'subject' => $emailLog->subject(),
            'mailer' => $emailLog->mailer(),
            'status' => $emailLog->status()->value,
            'error_message' => $emailLog->errorMessage(),
            'message_id' => $emailLog->messageId(),
            'sent_at' => $emailLog->sentAt(),
        ];
    }
}
