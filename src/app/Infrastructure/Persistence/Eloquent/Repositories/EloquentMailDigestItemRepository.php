<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Repositories;

use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Mail\Repositories\MailDigestItemRepositoryInterface;
use App\Domain\Mail\ValueObjects\MailDigestItem;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Persistence\Eloquent\Models\UserMailDigestItemModel;
use App\Infrastructure\PersonalData\NamedPeople;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

final readonly class EloquentMailDigestItemRepository implements MailDigestItemRepositoryInterface
{
    /** Who each line names (core#1152); its actor has a column of its own. */
    private const string PEOPLE_TABLE = 'user_mail_digest_item_people';

    public function __construct(
        private TimezoneServiceInterface $timezone,
    ) {}

    public function add(UserId $userId, string $category, string $line, ?string $url, ?string $subjectType, ?string $subjectId, ?string $actorId = null, array $namedPeople = []): void
    {
        DB::transaction(static function () use ($userId, $category, $line, $url, $subjectType, $subjectId, $actorId, $namedPeople): void {
            // Its name would come back in the next digest
            if (NamedPeople::anyErased($actorId === null ? $namedPeople : [PersonReference::account($actorId), ...$namedPeople])) {
                return;
            }

            $item = UserMailDigestItemModel::query()->create([
                'user_id' => $userId->value(),
                'category' => $category,
                'line' => $line,
                'url' => $url,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'actor_id' => $actorId,
            ]);
            NamedPeople::keep(self::PEOPLE_TABLE, 'user_mail_digest_item_id', $item->id, $namedPeople);
        });
    }

    public function deleteForActor(string $actorId): void
    {
        $this->deleteNaming([PersonReference::account($actorId)]);
        UserMailDigestItemModel::query()->where('actor_id', $actorId)->delete();
    }

    public function deleteNaming(array $people): void
    {
        foreach (NamedPeople::chunks($people) as $references) {
            UserMailDigestItemModel::query()
                ->whereIn('id', static fn ($query) => $query
                    ->select('user_mail_digest_item_id')
                    ->from(self::PEOPLE_TABLE)
                    ->whereIn('reference', $references))
                ->delete();
        }
    }

    public function deleteForSubject(string $type, string $id, ?string $category = null): int
    {
        return UserMailDigestItemModel::query()
            ->where('subject_type', $type)
            ->where('subject_id', $id)
            ->when($category !== null, static fn ($query) => $query->where('category', $category))
            ->delete();
    }

    public function userIdsWithItemsBefore(DateTimeInterface $before): array
    {
        /** @var list<string> */
        return UserMailDigestItemModel::query()
            ->where('created_at', '<', $this->bound($before))
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id')
            ->all();
    }

    public function takeForUser(UserId $userId, DateTimeInterface $before, Closure $choose, Closure $send): void
    {
        DB::transaction(function () use ($userId, $before, $choose, $send): void {
            // A second run at the same time waits here, then finds nothing left to send
            $rows = UserMailDigestItemModel::query()
                ->where('user_id', $userId->value())
                ->where('created_at', '<', $this->bound($before))
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($rows->isEmpty()) {
                return;
            }

            $kept = $choose(array_values($rows->map(fn (UserMailDigestItemModel $row): MailDigestItem => new MailDigestItem(
                id: $row->id,
                userId: $row->user_id,
                category: $row->category,
                line: $row->line,
                url: $row->url,
                subjectType: $row->subject_type,
                subjectId: $row->subject_id,
                createdAt: DateTimeImmutable::createFromInterface($row->created_at),
            ))->all()));

            UserMailDigestItemModel::query()->whereIn('id', array_diff($rows->modelKeys(), $kept))->delete();

            $send();
        });
    }

    public function pruneBefore(DateTimeInterface $before): int
    {
        return UserMailDigestItemModel::query()->where('created_at', '<', $this->bound($before))->delete();
    }

    /**
     * Query bindings bypass the model's zone handling: compare in the storage zone.
     */
    private function bound(DateTimeInterface $instant): string
    {
        return $this->timezone->toStorage($instant)->format('Y-m-d H:i:s');
    }
}
