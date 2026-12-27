<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\History;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalRedactionPreviewDTO;
use App\Application\Legal\DTOs\LegalRedactionResultDTO;
use App\Application\Legal\DTOs\LegalRedactionSnippetDTO;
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

    /** How many places are shown before covering */
    private const int SNIPPETS = 3;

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
            $latest = $this->latestIds();
            $this->assertNotTheLatest($version, $latest);
            $inVersion = $this->occurrences($version, $needle);

            if ($inVersion === 0) {
                throw LegalRedactionRefusedException::because(LegalRedactionRefusal::NotFound);
            }

            // It must be coverable, or the person is told before confirming
            $this->coveredColumns($version, $needle);

            ['coverable' => $coverable, 'stillIn' => $stillIn] = $this->othersSaying($needle, $version->id, $latest);
            $context = $this->contextOf($version, $needle);

            return new LegalRedactionPreviewDTO(
                inVersion: $inVersion,
                inOtherVersions: $coverable,
                inCurrentText: $this->currentTextSays($needle),
                stillIn: $stillIn,
                snippets: $context['snippets'],
                wordCuts: $context['word_cuts'],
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
        $stillIn = [];

        try {
            $covered = DB::transaction(function () use ($accountId, $versionId, $needle, $everywhere, &$stillIn): int {
                $version = $this->version($versionId, lock: true);
                // Every row is locked before the latest ones are looked up: a version saved meanwhile is not among the rows
                // locked here, and one saved after the lookup is never read as another version to cover
                $others = $everywhere ? $this->lockedOthers($version->id) : [];
                $latest = $this->latestIds();
                $this->assertNotTheLatest($version, $latest);

                if ($this->occurrences($version, $needle) === 0) {
                    throw LegalRedactionRefusedException::because(LegalRedactionRefusal::NotFound);
                }

                $targets = [$version];

                if ($everywhere) {
                    foreach ($others as $other) {
                        if (! $this->says($other, $needle)) {
                            continue;
                        }

                        // The last version of a page says what the page says now: it stays as it is
                        if (($latest[$other->page] ?? null) === $other->id) {
                            $stillIn[$other->page] = true;

                            continue;
                        }

                        $targets[] = $other;
                    }
                } else {
                    // Only this one is covered, but where the page says it now is told all the same
                    foreach ($this->othersSaying($needle, $version->id, $latest)['stillIn'] as $page) {
                        $stillIn[$page] = true;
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

        return new LegalRedactionResultDTO($covered, $this->inPageOrder($stillIn));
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
     *
     * @param  array<string, string>  $latest
     */
    private function assertNotTheLatest(LegalPageVersionModel $version, array $latest): void
    {
        if (($latest[$version->page] ?? null) === $version->id) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::LatestVersion);
        }
    }

    /**
     * The newest version of each page, by page.
     *
     * @return array<string, string>
     */
    private function latestIds(): array
    {
        $latest = [];

        foreach (array_keys(LegalPageService::LEGAL_PAGES) as $page) {
            $id = LegalPageVersionModel::query()->where('page', $page)->orderByDesc('created_at')->orderByDesc('id')->value('id');

            if (is_string($id)) {
                $latest[$page] = $id;
            }
        }

        return $latest;
    }

    /**
     * @param  array<string, bool>  $pages
     * @return list<string> in the order of the pages
     */
    private function inPageOrder(array $pages): array
    {
        return array_values(array_filter(array_keys(LegalPageService::LEGAL_PAGES), static fn (string $page): bool => isset($pages[$page])));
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
        return array_values(LegalPageVersionModel::query()->select(['id', 'page', 'content', 'rendered', 'redacted_at', 'redacted_by', 'fingerprint'])->where('id', '!=', $except)->orderBy('id')->lockForUpdate()->get()->all());
    }

    /**
     * Whether the version says it, in either text: told as soon as one does, and quickly for those that do not.
     */
    private function says(LegalPageVersionModel $version, string $needle): bool
    {
        return array_any(self::TEXT_COLUMNS, static fn (string $column): bool => LegalDatumRedaction::says((string) $version->{$column}, $needle));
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
            try {
                // It checks that nothing of it is left, in any case or way of writing it
                $covered[$column] = LegalDatumRedaction::cover((string) $version->{$column}, $needle);
            } catch (LegalRedactionRefusedException $exception) {
                if ($exception->reason !== LegalRedactionRefusal::NotFound) {
                    throw $exception;
                }
            }
        }

        return $covered;
    }

    /**
     * The other versions that say it: how many can be covered, and the pages whose last version says it and stays.
     *
     * @param  array<string, string>  $latest
     * @return array{coverable: int, stillIn: list<string>}
     */
    private function othersSaying(string $needle, string $except, array $latest): array
    {
        $coverable = 0;
        $stillIn = [];

        $rows = LegalPageVersionModel::query()->select(['id', 'page', 'content', 'rendered'])->where('id', '!=', $except)->orderBy('id')->lazy(self::CHUNK_SIZE);

        foreach ($rows as $row) {
            if (! $this->says($row, $needle)) {
                continue;
            }

            if (($latest[$row->page] ?? null) === $row->id) {
                $stillIn[$row->page] = true;

                continue;
            }

            $coverable++;
        }

        return ['coverable' => $coverable, 'stillIn' => $this->inPageOrder($stillIn)];
    }

    /**
     * A bit of text around the first places of the version, from the page as it showed it (or the text as written).
     *
     * @return array{snippets: list<LegalRedactionSnippetDTO>, word_cuts: int}
     */
    private function contextOf(LegalPageVersionModel $version, string $needle): array
    {
        foreach (self::TEXT_COLUMNS as $column) {
            $found = LegalDatumRedaction::context((string) $version->{$column}, $needle, self::SNIPPETS);

            if ($found['snippets'] !== []) {
                return [
                    'snippets' => array_map(static fn (array $snippet): LegalRedactionSnippetDTO => new LegalRedactionSnippetDTO($snippet['before'], $snippet['match'], $snippet['after'], $snippet['cuts_word']), $found['snippets']),
                    'word_cuts' => $found['word_cuts'],
                ];
            }
        }

        return ['snippets' => [], 'word_cuts' => 0];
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
