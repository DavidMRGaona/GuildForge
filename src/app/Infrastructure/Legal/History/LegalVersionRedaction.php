<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\History;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalRedactionPreviewDTO;
use App\Application\Legal\DTOs\LegalRedactionResultDTO;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalVersionRedactionInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use App\Domain\Legal\Text\LegalDatumRedaction;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Services\LegalPageService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Covers a datum in the old versions of the legal pages (core#1286). Nothing here writes the datum: the logs say
 * who and how many versions, the exceptions say why, never what.
 */
final readonly class LegalVersionRedaction implements LegalVersionRedactionInterface
{
    /** What is covered in each version: the text as written and the page as it showed it */
    private const array TEXT_COLUMNS = ['content', 'rendered'];

    private const string PERMISSION = 'privacy.manage';

    private const string PAGES_PERMISSION = 'pages.manage';

    private const int CHUNK_SIZE = 50;

    public function __construct(
        private ImpersonationContextInterface $impersonation,
        private AuthorizationServiceInterface $authorization,
        private SettingsServiceInterface $settings,
        private LegalTextRendererInterface $renderer,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function preview(string $accountId, string $versionId, string $datum): LegalRedactionPreviewDTO
    {
        $this->assertMayCover($accountId);
        $needle = LegalDatumRedaction::validated($datum);

        try {
            $version = $this->version($versionId);
            $this->assertNotTheLatest($version);
            $inVersion = $this->occurrences($version, $needle);

            if ($inVersion === 0) {
                throw LegalRedactionRefusedException::because(LegalRedactionRefusal::NotFound);
            }

            // It must be coverable, or the person is told before confirming
            $this->coveredColumns($version, $needle);

            return new LegalRedactionPreviewDTO(
                inVersion: $inVersion,
                inOtherVersions: $this->versionsSaying($needle, except: $version->id),
                inCurrentText: $this->currentTextSays($needle),
            );
        } catch (LegalRedactionRefusedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('A datum of the legal pages could not be looked for', ['exception' => $exception::class]);

            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::Unavailable);
        }
    }

    public function cover(string $accountId, string $versionId, string $datum, bool $everywhere): LegalRedactionResultDTO
    {
        $this->assertMayCover($accountId);
        $needle = LegalDatumRedaction::validated($datum);

        try {
            $covered = DB::transaction(function () use ($accountId, $versionId, $needle, $everywhere): int {
                $version = $this->version($versionId, lock: true);
                $this->assertNotTheLatest($version);

                if ($this->occurrences($version, $needle) === 0) {
                    throw LegalRedactionRefusedException::because(LegalRedactionRefusal::NotFound);
                }

                $targets = [$version];

                if ($everywhere) {
                    foreach ($this->lockedOthers($version->id) as $other) {
                        if ($this->occurrences($other, $needle) > 0) {
                            $this->assertNotTheLatest($other);
                            $targets[] = $other;
                        }
                    }
                }

                // All or nothing: one that cannot be covered safely stops the whole of it
                $changes = [];

                foreach ($targets as $target) {
                    $changes[$target->id] = $this->coveredColumns($target, $needle);
                }

                $day = Carbon::instance($this->timezone->toStorage($this->timezone->today()));

                foreach ($targets as $target) {
                    // The fingerprint goes too: it was made of the text with the datum, and only the latest version's is
                    // ever compared (a version that is not the latest is the only kind that is covered)
                    $target->forceFill($changes[$target->id] + ['fingerprint' => '']);
                    $target->redacted_at ??= $day;
                    $target->redacted_by ??= $accountId;
                    $target->save();
                }

                return count($targets);
            });
        } catch (LegalRedactionRefusedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('A datum of the legal pages could not be covered', ['actor_id' => $accountId, 'exception' => $exception::class]);

            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::Unavailable);
        }

        Log::info('A datum was covered in versions of the legal pages', ['actor_id' => $accountId, 'versions' => $covered]);

        return new LegalRedactionResultDTO($covered);
    }

    private function assertMayCover(string $accountId): void
    {
        if ($this->impersonation->isActive()) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::Impersonating);
        }

        $account = Str::isUuid($accountId) ? UserModel::query()->find($accountId) : null;

        if ($account === null
            || ! $this->authorization->can($account, self::PERMISSION)
            || ! $this->authorization->can($account, self::PAGES_PERMISSION)) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::NotAllowed);
        }
    }

    /**
     * The last version of a page is what the fingerprint of the daily review is compared with, and it is what the page
     * says now: the datum is taken out of the text first, which keeps a new version, and then the old one may be covered.
     */
    private function assertNotTheLatest(LegalPageVersionModel $version): void
    {
        $newer = LegalPageVersionModel::query()
            ->where('page', $version->page)
            ->where(static function ($query) use ($version): void {
                $query->where('created_at', '>', $version->created_at)
                    ->orWhere(static function ($same) use ($version): void {
                        $same->where('created_at', $version->created_at)->where('id', '>', $version->id);
                    });
            })
            ->exists();

        if (! $newer) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::LatestVersion);
        }
    }

    private function version(string $id, bool $lock = false): LegalPageVersionModel
    {
        $query = LegalPageVersionModel::query()->whereKey($id);

        if ($lock) {
            $query->lockForUpdate();
        }

        $version = Str::isUuid($id) ? $query->first() : null;

        return $version ?? throw LegalRedactionRefusedException::because(LegalRedactionRefusal::VersionNotFound);
    }

    /**
     * @return list<LegalPageVersionModel> every other version, locked
     */
    private function lockedOthers(string $except): array
    {
        return array_values(LegalPageVersionModel::query()->where('id', '!=', $except)->orderBy('id')->lockForUpdate()->get()->all());
    }

    private function occurrences(LegalPageVersionModel $version, string $needle): int
    {
        return max(...array_map(static fn (string $column): int => LegalDatumRedaction::count((string) $version->{$column}, $needle), self::TEXT_COLUMNS));
    }

    /**
     * The columns of the version that say it, covered.
     *
     * @return array<string, string>
     *
     * @throws LegalRedactionRefusedException
     */
    private function coveredColumns(LegalPageVersionModel $version, string $needle): array
    {
        $covered = [];

        foreach (self::TEXT_COLUMNS as $column) {
            $text = (string) $version->{$column};

            if (LegalDatumRedaction::count($text, $needle) > 0) {
                $covered[$column] = LegalDatumRedaction::cover($text, $needle);

                // What is stored must not say it any more, whatever the case or the way it is written
                if (LegalDatumRedaction::count($covered[$column], $needle) > 0) {
                    throw LegalRedactionRefusedException::because(LegalRedactionRefusal::UnsafePlace);
                }
            }
        }

        return $covered;
    }

    private function versionsSaying(string $needle, string $except): int
    {
        $count = 0;

        $rows = LegalPageVersionModel::query()->select(['id', 'content', 'rendered'])->where('id', '!=', $except)->orderBy('id')->lazy(self::CHUNK_SIZE);

        foreach ($rows as $row) {
            if ($this->occurrences($row, $needle) > 0) {
                $count++;
            }
        }

        return $count;
    }

    private function currentTextSays(string $needle): bool
    {
        foreach (LegalPageService::LEGAL_PAGES as $page) {
            $stored = (string) $this->settings->getStored($page['prefix'].'content', '');

            if ($stored !== '' && (LegalDatumRedaction::count($stored, $needle) > 0 || LegalDatumRedaction::count($this->renderer->render($stored), $needle) > 0)) {
                return true;
            }
        }

        return false;
    }
}
