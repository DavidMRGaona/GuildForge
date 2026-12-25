<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\History;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\LegalPageVersionDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The history of the legal pages (core#1286). The caller's transaction decides: whatever fails here fails the
 * save, so a text is never published without its version.
 */
final readonly class LegalPageVersions implements LegalPageVersionsInterface
{
    public function __construct(
        private LegalPageServiceInterface $pages,
        private ImpersonationContextInterface $impersonation,
    ) {}

    public function recordChange(
        string $page,
        LegalPageSnapshotDTO $before,
        LegalPageSnapshotDTO $after,
        ?string $actorId,
        LegalVersionReason $reason = LegalVersionReason::Saved,
        LegalTextKind $kind = LegalTextKind::Own,
    ): bool {
        if ($this->normalise($before->content) === $this->normalise($after->content)) {
            return false;
        }

        if ($this->impersonation->isActive()) {
            throw LegalHistoryNotWritableException::impersonating();
        }

        try {
            DB::transaction(function () use ($page, $before, $after, $actorId, $reason, $kind): void {
                // The text the page had before there was a history is the first version, with nobody's name
                if (trim($before->content) !== '' && ! LegalPageVersionModel::query()->where('page', $page)->exists()) {
                    $this->write($page, $kind, LegalVersionReason::BeforeHistory, $before, null);
                }

                $this->write($page, $kind, $reason, $after, $actorId);
            });
        } catch (Throwable $exception) {
            Log::warning('A version of a legal page could not be written', ['page' => $page, 'exception' => $exception::class]);

            throw LegalHistoryNotWritableException::unavailable();
        }

        return true;
    }

    public function forPage(string $page, int $limit = 100): array
    {
        return LegalPageVersionModel::query()
            ->where('page', $page)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(static fn (LegalPageVersionModel $row): LegalPageVersionDTO => new LegalPageVersionDTO(
                id: $row->id,
                page: $row->page,
                kind: LegalTextKind::from($row->kind),
                reason: LegalVersionReason::from($row->reason),
                content: $row->content,
                rendered: $row->rendered,
                published: $row->published,
                changedBy: $row->changed_by,
                createdAt: DateTimeImmutable::createFromInterface($row->created_at),
            ))
            ->values()
            ->all();
    }

    private function write(string $page, LegalTextKind $kind, LegalVersionReason $reason, LegalPageSnapshotDTO $text, ?string $actorId): void
    {
        LegalPageVersionModel::query()->create([
            'id' => (string) Str::uuid7(),
            'page' => $page,
            'kind' => $kind->value,
            'reason' => $reason->value,
            'content' => $text->content,
            'rendered' => $this->pages->render($text->content),
            'published' => $text->published,
            'changed_by' => $actorId,
            'created_at' => now(),
        ]);
    }

    private function normalise(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }
}
