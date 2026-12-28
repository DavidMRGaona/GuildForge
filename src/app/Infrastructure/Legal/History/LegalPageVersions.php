<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\History;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\LegalPageVersionDTO;
use App\Application\Legal\DTOs\LegalPageVersionTextsDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\LegalVersionReason;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Text\LegalTextFingerprint;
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
        private LegalTextRendererInterface $renderer,
        private ImpersonationContextInterface $impersonation,
        private LegalTextStoreInterface $store,
    ) {}

    public function recordChange(
        string $page,
        ?LegalPageSnapshotDTO $before,
        LegalPageSnapshotDTO $after,
        ?string $actorId,
        LegalVersionReason $reason = LegalVersionReason::Saved,
    ): bool {
        $afterShown = $after->rendered ?? $this->renderer->renderReadable($after->content, $after->kind);
        $afterFingerprint = $this->fingerprintOf($afterShown, $after->published);
        $beforeShown = '';
        $beforeFingerprint = null;

        if ($before instanceof LegalPageSnapshotDTO) {
            $beforeShown = $before->rendered ?? $this->renderer->renderReadable($before->content, $before->kind);
            $beforeFingerprint = $this->fingerprintOf($beforeShown, $before->published);
        }
        $last = $this->lastFingerprint($page);

        // With no `$before` (what the page showed could not be read) nothing is known about it: it is not kept as
        // a baseline nor as a review, and the save is kept when it changes what the last version says
        $baseline = false;
        $unseen = false;

        if ($last === null) {
            // No history: the text the page had is the first version, when the save changes what the page shows
            if ($beforeFingerprint === $afterFingerprint || ((! $before instanceof LegalPageSnapshotDTO || LegalTextFingerprint::blank($before->content)) && LegalTextFingerprint::blank($after->content))) {
                return false;
            }

            $baseline = $before instanceof LegalPageSnapshotDTO && ! LegalTextFingerprint::blank($before->content);
            $saves = true;
        } elseif ($beforeFingerprint === null) {
            $saves = $afterFingerprint !== $last;
        } else {
            // The page may have changed by itself since the last version (a period, a module): that is not this save's
            $unseen = $last !== $beforeFingerprint;
            $saves = $afterFingerprint !== $beforeFingerprint;
        }

        if (! $unseen && ! $baseline && ! $saves) {
            return false;
        }

        if ($this->impersonation->isActive()) {
            throw LegalHistoryNotWritableException::impersonating();
        }

        $this->write(function () use ($page, $reason, $before, $beforeShown, $beforeFingerprint, $after, $afterShown, $afterFingerprint, $actorId, $baseline, $unseen, $saves): void {
            if ($before instanceof LegalPageSnapshotDTO) {
                if ($baseline) {
                    $this->insert($page, $before->kind, LegalVersionReason::BeforeHistory, $before->content, $beforeShown, $before->published, null, $beforeFingerprint);
                }

                if ($unseen) {
                    $this->insert($page, $before->kind, LegalVersionReason::Reviewed, $before->content, $beforeShown, $before->published, null, $beforeFingerprint);
                }
            }

            if ($saves) {
                $this->insert($page, $after->kind, $reason, $after->content, $afterShown, $after->published, $actorId, $afterFingerprint);
            }
        }, $page);

        return true;
    }

    public function keepReplaced(string $page, LegalPageSnapshotDTO $text, ?string $actorId, bool $shownNow = false): bool
    {
        if (LegalTextFingerprint::blank($text->content)) {
            return false;
        }

        try {
            if (LegalPageVersionModel::query()->where('page', $page)->where('kind', $text->kind->value)->where('content', $text->content)->exists()) {
                return false;
            }
        } catch (Throwable $exception) {
            Log::warning('The history of a legal page could not be read', ['page' => $page, 'exception' => $exception::class]);

            throw LegalHistoryNotWritableException::unavailable();
        }

        // The save's own version of what the page showed goes in its place
        if ($shownNow && $text->rendered !== null && $this->lastFingerprint($page) !== $this->fingerprintOf($text->rendered, $text->published)) {
            return false;
        }

        if ($this->impersonation->isActive()) {
            throw LegalHistoryNotWritableException::impersonating();
        }

        // With a datum that cannot be read now, the text as it was written: what matters is not to lose it
        $shown = $text->rendered ?? $this->renderer->renderReadableOrNull($text->content, $text->kind) ?? $text->content;
        $this->write(fn () => $this->insert($page, $text->kind, LegalVersionReason::Replaced, $text->content, $shown, $text->published, $actorId), $page);

        return true;
    }

    public function reviewCurrent(string $page): bool
    {
        try {
            return DB::transaction(function () use ($page): bool {
                // The same rows a save locks: read, render and compare while no save can come between them
                $current = $this->store->read(lock: true)[$page] ?? null;

                if ($current === null) {
                    return false;
                }

                $shown = $this->renderer->renderReadable($current->content, $current->kind);
                $fingerprint = $this->fingerprintOf($shown, $current->published);
                $last = $this->lastFingerprint($page);

                if ($last === $fingerprint || ($last === null && LegalTextFingerprint::blank($current->content))) {
                    return false;
                }

                $this->insert(
                    $page,
                    $current->kind,
                    $last === null ? LegalVersionReason::BeforeHistory : LegalVersionReason::Reviewed,
                    $current->content,
                    $shown,
                    $current->published,
                    null,
                    $fingerprint,
                );

                return true;
            });
        } catch (LegalHistoryNotWritableException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('A version of a legal page could not be written', ['page' => $page, 'exception' => $exception::class]);

            throw LegalHistoryNotWritableException::unavailable();
        }
    }

    public function versionInForce(string $page): ?LegalPageVersionDTO
    {
        try {
            $current = $this->store->read()[$page] ?? null;

            if ($current === null) {
                return null;
            }

            $fingerprint = $this->fingerprintOf($this->renderer->renderReadable($current->content, $current->kind), $current->published);
            $last = $this->lastVersion($page);

            // Most of the times, and nobody waits for anybody. A save in between shows as a difference, and then the
            // review reads it all again with the rows held
            if ($last instanceof LegalPageVersionModel && $last->fingerprint === $fingerprint) {
                return $this->described($last);
            }

            $this->reviewCurrent($page);
            $last = $this->lastVersion($page);

            return $last instanceof LegalPageVersionModel ? $this->described($last) : null;
        } catch (LegalHistoryNotWritableException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('The version in force of a legal page could not be read', ['page' => $page, 'exception' => $exception::class]);

            throw LegalHistoryNotWritableException::unavailable();
        }
    }

    public function forPage(string $page, int $limit = 100): array
    {
        // Only the columns a list needs: the two texts of each version are never loaded here
        $rows = LegalPageVersionModel::query()
            ->select(['id', 'page', 'kind', 'reason', 'published', 'changed_by', 'created_at', 'redacted_at'])
            ->where('page', $page)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get();

        return array_values($rows->map($this->described(...))->all());
    }

    public function find(string $id): ?LegalPageVersionTextsDTO
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $row = LegalPageVersionModel::query()->find($id);

        if ($row === null) {
            return null;
        }

        return new LegalPageVersionTextsDTO(
            id: $row->id,
            page: $row->page,
            kind: LegalTextKind::from($row->kind),
            reason: LegalVersionReason::from($row->reason),
            published: $row->published,
            changedBy: $row->changed_by,
            createdAt: DateTimeImmutable::createFromInterface($row->created_at),
            redactedAt: $row->redacted_at === null ? null : DateTimeImmutable::createFromInterface($row->redacted_at),
            content: $row->content,
            rendered: $row->rendered,
        );
    }

    private function described(LegalPageVersionModel $row): LegalPageVersionDTO
    {
        return new LegalPageVersionDTO(
            id: $row->id,
            page: $row->page,
            kind: LegalTextKind::from($row->kind),
            reason: LegalVersionReason::from($row->reason),
            published: $row->published,
            changedBy: $row->changed_by,
            createdAt: DateTimeImmutable::createFromInterface($row->created_at),
            redactedAt: $row->redacted_at === null ? null : DateTimeImmutable::createFromInterface($row->redacted_at),
        );
    }

    /** Without its texts */
    private function lastVersion(string $page): ?LegalPageVersionModel
    {
        return LegalPageVersionModel::query()->withoutTexts()->addSelect('fingerprint')->latestShown($page)->first();
    }

    private function lastFingerprint(string $page): ?string
    {
        try {
            $last = LegalPageVersionModel::query()->latestShown($page)->value('fingerprint');
        } catch (Throwable $exception) {
            Log::warning('The history of a legal page could not be read', ['page' => $page, 'exception' => $exception::class]);

            throw LegalHistoryNotWritableException::unavailable();
        }

        return is_string($last) ? $last : null;
    }

    /**
     * @param  callable(): void  $writes
     */
    private function write(callable $writes, string $page): void
    {
        try {
            DB::transaction(static function () use ($writes): void {
                $writes();
            });
        } catch (Throwable $exception) {
            Log::warning('A version of a legal page could not be written', ['page' => $page, 'exception' => $exception::class]);

            throw LegalHistoryNotWritableException::unavailable();
        }
    }

    /**
     * Keyed with the site's own key (a value kept in a version cannot be checked against a guessed text), apart
     * from the key's other uses. Turning the key means the next review keeps one version per page, with no author.
     */
    private function fingerprintOf(string $shown, bool $published): string
    {
        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            Log::warning('A legal text could not be fingerprinted: the application key is missing');

            throw LegalHistoryNotWritableException::unavailable();
        }

        return LegalTextFingerprint::of($shown, $published, 'legal-text-fingerprint|'.$key);
    }

    private function insert(string $page, LegalTextKind $kind, LegalVersionReason $reason, string $content, string $shown, bool $published, ?string $actorId, ?string $fingerprint = null): void
    {
        LegalPageVersionModel::query()->create([
            'id' => (string) Str::uuid7(),
            'page' => $page,
            'kind' => $kind->value,
            'reason' => $reason->value,
            'content' => $content,
            'rendered' => $shown,
            'published' => $published,
            'fingerprint' => $fingerprint ?? $this->fingerprintOf($shown, $published),
            'changed_by' => $actorId,
            'created_at' => now(),
        ]);
    }
}
