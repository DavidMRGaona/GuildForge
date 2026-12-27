<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\History;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalDatumGroupDTO;
use App\Application\Legal\DTOs\LegalDatumSearchDTO;
use App\Application\Legal\DTOs\LegalRedactionResultDTO;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalVersionRedactionInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Legal\Enums\LegalDatumPlaceKind;
use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use App\Domain\Legal\Text\LegalDatumPlace;
use App\Domain\Legal\Text\LegalDatumRedaction;
use App\Domain\Legal\Text\LegalDatumSite;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionCoveringModel;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Services\LegalPageService;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Looks for a datum in the versions of the legal pages and covers the chosen places (core#1286). One version is read at a
 * time, however many there are. Nothing here writes the datum: the logs say who and how many, the exceptions why.
 */
final readonly class LegalVersionRedaction implements LegalVersionRedactionInterface
{
    /** More different phrases than anybody can go through one by one: the datum is too common */
    public const int MAX_GROUPS = 300;

    /** The same for places, whether or not they read the same */
    public const int MAX_PLACES = 5000;

    private const string PERMISSION = 'privacy.manage';

    private const string PAGES_PERMISSION = 'pages.manage';

    /** How much of its paragraph is shown on each side of a place */
    private const int AROUND = 90;

    public function __construct(
        private ImpersonationContextInterface $impersonation,
        private AuthorizationServiceInterface $authorization,
        private SettingsServiceInterface $settings,
        private LegalTextRendererInterface $renderer,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function search(string $accountId, #[\SensitiveParameter] string $datum): LegalDatumSearchDTO
    {
        $this->assertMayCover($accountId);
        $datum = LegalDatumRedaction::validated($datum);

        return $this->guarded('looked for', $accountId, function () use ($datum): LegalDatumSearchDTO {
            $latest = $this->latestIds();
            $groups = [];
            $places = 0;

            foreach (array_keys(LegalPageService::LEGAL_PAGES) as $page) {
                $versions = LegalPageVersionModel::query()->select(['id', 'page', 'created_at'])->where('page', $page)->orderByDesc('created_at')->orderByDesc('id')->get();

                foreach ($versions as $version) {
                    foreach ($this->sitesOf($version->id, $datum) as $print => $site) {
                        $phrase = $this->phrase($site, $version->page, $version->id === ($latest[$page] ?? null));
                        $id = 'g'.substr(sha1(json_encode($phrase, JSON_THROW_ON_ERROR)), 0, 16);
                        $groups[$id] ??= ['phrase' => $phrase, 'versions' => []];
                        $groups[$id]['versions'][$version->id]['at'] = DateTimeImmutable::createFromInterface($version->created_at);
                        $groups[$id]['versions'][$version->id]['places'][] = $print;

                        if (++$places > self::MAX_PLACES || count($groups) > self::MAX_GROUPS) {
                            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::TooManyPlaces);
                        }
                    }
                }
            }

            $found = array_map(static fn (string $id, array $group): LegalDatumGroupDTO => new LegalDatumGroupDTO($id, ...$group['phrase'], versions: $group['versions']), array_keys($groups), array_values($groups));
            $shown = array_column(array_filter($found, static fn (LegalDatumGroupDTO $group): bool => $group->latest), 'page');

            return new LegalDatumSearchDTO($found, array_values(array_diff($this->pagesSayingItNow($datum), $shown)));
        });
    }

    public function cover(string $accountId, #[\SensitiveParameter] string $datum, array $chosen): LegalRedactionResultDTO
    {
        $this->assertMayCover($accountId);
        $datum = LegalDatumRedaction::validated($datum);
        $chosen = array_filter($chosen, static fn (array $prints): bool => $prints !== []);

        if ($chosen === []) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::NothingMarked);
        }

        $result = $this->guarded('covered', $accountId, fn (): LegalRedactionResultDTO => DB::transaction(function () use ($accountId, $datum, $chosen): LegalRedactionResultDTO {
            $ids = array_filter(array_keys($chosen), Str::isUuid(...));
            // All of them at once and always in the same order: two people covering at the same time wait for each other
            $versions = LegalPageVersionModel::query()->select(['id', 'page'])->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            // Looked up once they are locked: a version saved meanwhile only makes one more of these an old one
            $latest = $this->latestIds();

            if ($versions->count() !== count($chosen) || $versions->contains(static fn (LegalPageVersionModel $version): bool => ($latest[$version->page] ?? null) === $version->id)) {
                throw LegalRedactionRefusedException::because(LegalRedactionRefusal::Changed);
            }

            $day = Carbon::instance($this->timezone->toStorage($this->timezone->today()));
            $covered = 0;

            foreach ($versions as $version) {
                $covered += $this->coverIn($version->id, $datum, $chosen[$version->id], $day);
                LegalPageVersionCoveringModel::query()->create(['id' => (string) Str::uuid7(), 'version_id' => $version->id, 'covered_by' => $accountId, 'covered_at' => $day]);
            }

            return new LegalRedactionResultDTO($covered, $versions->count());
        }));

        Log::info('A datum was covered in versions of the legal pages', ['actor_id' => $accountId, 'versions' => $result->versions, 'places' => $result->places]);

        return $result;
    }

    /**
     * Covers the chosen places of one version in its two texts.
     *
     * @param  list<string>  $prints
     */
    private function coverIn(string $id, #[\SensitiveParameter] string $datum, array $prints, Carbon $day): int
    {
        $version = $this->texts($id);
        $sites = array_intersect_key($this->sitesOf($version, $datum), array_flip($prints));

        // Each one is still there, word by word, exactly where it was when it was shown
        if (count($sites) !== count($prints)) {
            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::Changed);
        }

        $places = static fn (string $text): array => array_values(array_filter(array_map(static fn (LegalDatumSite $site): ?LegalDatumPlace => $site->{$text}, $sites)));

        $version->forceFill([
            'content' => LegalDatumRedaction::cover($version->content, $places('written')),
            'rendered' => LegalDatumRedaction::cover($version->rendered, $places('shown')),
            // Made of the text with the datum. Only the latest version's is ever compared, and that one is never covered
            'fingerprint' => '',
            'redacted_at' => $day,
        ])->save();

        return count($sites);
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
     * Whatever fails is told as such, with nothing of the datum: a message of the database might carry it.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function guarded(string $what, string $accountId, callable $work): mixed
    {
        try {
            return $work();
        } catch (LegalRedactionRefusedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('A datum of the legal pages could not be '.$what, ['actor_id' => $accountId, 'exception' => $exception::class]);

            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::Unavailable);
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

    private function texts(string $id): LegalPageVersionModel
    {
        return LegalPageVersionModel::query()->select(['id', 'content', 'rendered'])->findOrFail($id);
    }

    /**
     * The places of a version by their fingerprint: keyed, of the version, the datum, which of its texts, the bytes and
     * the whole paragraph around. Anything that moved or reads another way has another one.
     *
     * @return array<string, LegalDatumSite>
     */
    private function sitesOf(string|LegalPageVersionModel $version, #[\SensitiveParameter] string $datum): array
    {
        $version = is_string($version) ? $this->texts($version) : $version;
        $key = config('app.key');

        if (! is_string($key) || $key === '') {
            throw new RuntimeException('The application key is missing.');
        }

        $print = static fn (?LegalDatumPlace $place): ?array => $place instanceof LegalDatumPlace ? [$place->kind->value, $place->from, $place->to, $place->context] : null;
        $sites = [];

        foreach (LegalDatumSite::of($version->content, $version->rendered, $datum) as $site) {
            $sites[substr(hash_hmac('sha256', json_encode([$version->id, $datum, $print($site->written), $print($site->shown)], JSON_THROW_ON_ERROR), 'legal-datum-place|'.$key), 0, 32)] = $site;
        }

        return $sites;
    }

    /**
     * What a place reads like, which is what groups the versions.
     *
     * @return array{page: string, kind: LegalDatumPlaceKind, before: string, match: string, after: string, asWritten: ?string, onlyIn: ?string, latest: bool}
     */
    private function phrase(LegalDatumSite $site, string $page, bool $latest): array
    {
        $place = $site->place();
        [$before, $after] = $this->around($place);
        $written = ! $site->written instanceof LegalDatumPlace || ! $site->shown instanceof LegalDatumPlace ? null : implode($site->written->match, $this->around($site->written));

        return [
            'page' => $page,
            'kind' => $place->kind,
            'before' => $before,
            'match' => $place->match,
            'after' => $after,
            'asWritten' => $written === $before.$place->match.$after ? null : $written,
            'onlyIn' => match (true) {
                ! $site->shown instanceof LegalDatumPlace => 'written',
                ! $site->written instanceof LegalDatumPlace => 'shown',
                default => null,
            },
            'latest' => $latest,
        ];
    }

    /**
     * @return array{0: string, 1: string} a bit of text before and after, cut between words
     */
    private function around(LegalDatumPlace $place): array
    {
        $before = mb_strlen($place->before) <= self::AROUND ? $place->before : '…'.preg_replace('/^\S*\s/u', '', mb_substr($place->before, -self::AROUND));
        $after = mb_strlen($place->after) <= self::AROUND ? $place->after : preg_replace('/\s\S*$/u', '', mb_substr($place->after, 0, self::AROUND)).'…';

        return [$before, $after];
    }

    /**
     * @return list<string> the pages whose text in the editor says it, as written or filled in
     */
    private function pagesSayingItNow(#[\SensitiveParameter] string $datum): array
    {
        $pages = [];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            $stored = (string) $this->settings->getStored($page['prefix'].'content', '');

            if ($stored !== '' && (LegalDatumRedaction::find($stored, $datum) !== [] || LegalDatumRedaction::find($this->renderer->render($stored), $datum) !== [])) {
                $pages[] = $slug;
            }
        }

        return $pages;
    }
}
