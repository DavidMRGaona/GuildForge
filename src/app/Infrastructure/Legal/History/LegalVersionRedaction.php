<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\History;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalDatumGroupDTO;
use App\Application\Legal\DTOs\LegalDatumSearchDTO;
use App\Application\Legal\DTOs\LegalRedactionResultDTO;
use App\Application\Legal\DTOs\PrivacyPolicyStateDTO;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\LegalVersionRedactionInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Legal\Enums\LegalDatumPlaceKind;
use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Enums\LegalTextKind;
use App\Domain\Legal\Enums\PrivacyPolicyMode;
use App\Domain\Legal\Enums\PrivacyPolicyText;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use App\Domain\Legal\Text\LegalDatumPlace;
use App\Domain\Legal\Text\LegalDatumRedaction;
use App\Domain\Legal\Text\LegalDatumSite;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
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

    /** The same when two paragraphs of a version read the same with only that */
    private const int PARAGRAPH = 900;

    public function __construct(
        private ImpersonationContextInterface $impersonation,
        private AuthorizationServiceInterface $authorization,
        private SettingsServiceInterface $settings,
        private LegalTextStoreInterface $store,
        private LegalTextRendererInterface $renderer,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function search(string $accountId, #[\SensitiveParameter] string $datum): LegalDatumSearchDTO
    {
        $this->assertMayCover($accountId);
        $datum = LegalDatumRedaction::validated($datum);

        return $this->guarded('looked for', $accountId, function () use ($datum): LegalDatumSearchDTO {
            $latest = $this->latestIds();
            $phrases = [];
            $places = 0;

            foreach (array_keys(LegalPageService::LEGAL_PAGES) as $page) {
                $versions = LegalPageVersionModel::query()->select(['id', 'page', 'created_at'])->where('page', $page)->orderByDesc('created_at')->orderByDesc('id')->get();

                foreach ($versions as $version) {
                    $isLatest = $version->id === ($latest[$page] ?? null);

                    foreach ($this->sitesOf($version->id, $datum) as $print => $site) {
                        $phrase = $this->phrase($site, $page, $isLatest, self::AROUND);
                        $id = $this->idOf($phrase);
                        $whole = $site->written?->context.'|'.$site->shown?->context;
                        $phrases[$id]['phrase'] = $phrase;
                        $phrases[$id]['paragraphs'][$whole] ??= ['phrase' => $this->phrase($site, $page, $isLatest, self::PARAGRAPH), 'versions' => []];
                        $phrases[$id]['paragraphs'][$whole]['versions'][$version->id]['at'] = DateTimeImmutable::createFromInterface($version->created_at);
                        $phrases[$id]['paragraphs'][$whole]['versions'][$version->id]['places'][] = $print;

                        if (++$places > self::MAX_PLACES) {
                            throw LegalRedactionRefusedException::because(LegalRedactionRefusal::TooManyPlaces);
                        }
                    }
                }
            }

            $found = array_merge(...array_map(fn (array $phrase): array => $this->groupsOf($phrase['phrase'], $phrase['paragraphs']), array_values($phrases)));

            if (count($found) > self::MAX_GROUPS) {
                throw LegalRedactionRefusedException::because(LegalRedactionRefusal::TooManyPlaces);
            }

            $shown = array_column(array_filter($found, static fn (LegalDatumGroupDTO $group): bool => $group->latest), 'page');

            $policy = $this->store->privacyPolicy();

            return new LegalDatumSearchDTO(
                $found,
                array_values(array_diff($this->pagesSayingItNow($datum, $policy), $shown)),
                $this->policyTextsSayingIt($datum, $policy),
                $policy->usesAssembled(),
            );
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
     * The newest version of each page, by page. An own text kept before it was replaced is never one: it says nothing of
     * what the page shows, so it can be covered.
     *
     * @return array<string, string>
     */
    private function latestIds(): array
    {
        $latest = [];

        foreach (array_keys(LegalPageService::LEGAL_PAGES) as $page) {
            $id = LegalPageVersionModel::query()->latestShown($page)->value('id');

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
     * The places of a version by their fingerprint: keyed, of the version, which of its texts, the bytes and the whole
     * paragraph around. Anything that moved or reads another way has another one.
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
            $sites[substr(hash_hmac('sha256', json_encode([$version->id, $print($site->written), $print($site->shown)], JSON_THROW_ON_ERROR), 'legal-datum-place|'.$key), 0, 32)] = $site;
        }

        return $sites;
    }

    /**
     * The rows of places that read the same with a bit of text around: one for all the versions. When a version has two
     * of them in paragraphs that are not the same (`Demandado: … Ana …`, `Demandante: … Ana …`), each paragraph is a row
     * and is shown whole, so the person can tell them apart.
     *
     * @param  array{page: string, kind: LegalDatumPlaceKind, before: string, match: string, after: string, linkText: ?string, asWritten: ?string, onlyIn: ?string, latest: bool}  $phrase
     * @param  array<string, array{phrase: array{page: string, kind: LegalDatumPlaceKind, before: string, match: string, after: string, linkText: ?string, asWritten: ?string, onlyIn: ?string, latest: bool}, versions: array<string, array{at: DateTimeImmutable, places: list<string>}>}>  $paragraphs  by their whole context
     * @return list<LegalDatumGroupDTO>
     */
    private function groupsOf(array $phrase, array $paragraphs): array
    {
        $versions = array_column($paragraphs, 'versions');
        $together = array_replace(...$versions);

        if (array_sum(array_map(count(...), $versions)) > count($together)) {
            return array_map(fn (array $paragraph, string $whole): LegalDatumGroupDTO => new LegalDatumGroupDTO($this->idOf([$paragraph['phrase'], $whole]), ...$paragraph['phrase'], versions: $paragraph['versions']), array_values($paragraphs), array_keys($paragraphs));
        }

        uasort($together, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return [new LegalDatumGroupDTO($this->idOf($phrase), ...$phrase, versions: $together)];
    }

    /**
     * @param  array<int|string, mixed>  $what
     */
    private function idOf(array $what): string
    {
        return 'g'.substr(sha1(json_encode($what, JSON_THROW_ON_ERROR)), 0, 16);
    }

    /**
     * What a place reads like, with so many characters on each side.
     *
     * @return array{page: string, kind: LegalDatumPlaceKind, before: string, match: string, after: string, linkText: ?string, asWritten: ?string, onlyIn: ?string, latest: bool}
     */
    private function phrase(LegalDatumSite $site, string $page, bool $latest, int $around): array
    {
        $place = $site->place();
        [$before, $after] = $this->around($place, $around);
        $written = ! $site->written instanceof LegalDatumPlace || ! $site->shown instanceof LegalDatumPlace ? null : implode($site->written->match, $this->around($site->written, $around));

        return [
            'page' => $page,
            'kind' => $place->kind,
            'before' => $before,
            'match' => $place->match,
            'after' => $after,
            'linkText' => $place->linkText === null ? null : Str::limit($place->linkText, $around, '…'),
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
    private function around(LegalDatumPlace $place, int $around): array
    {
        $before = mb_strlen($place->before) <= $around ? $place->before : '…'.preg_replace('/^\S*\s/u', '', mb_substr($place->before, -$around));
        $after = mb_strlen($place->after) <= $around ? $place->after : preg_replace('/\s\S*$/u', '', mb_substr($place->after, 0, $around)).'…';

        return [$before, $after];
    }

    /**
     * @return list<string> the pages that show the text of their editor and whose text says it, as written or filled in
     */
    private function pagesSayingItNow(#[\SensitiveParameter] string $datum, PrivacyPolicyStateDTO $policy): array
    {
        $pages = [];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            // The one of the policy is only what the page shows in one of its modes
            if ($slug === PrivacyPolicyKeys::SLUG && $policy->mode !== PrivacyPolicyMode::Own) {
                continue;
            }

            if ($this->says((string) $this->settings->getStored($page['prefix'].'content', ''), $datum)) {
                $pages[] = $slug;
            }
        }

        return $pages;
    }

    /**
     * The texts kept of the policy apart from an own text in use, which counts as any other page: each one is mended in
     * another place, and one that is not in use now may come back.
     *
     * @return array<string, bool> PrivacyPolicyText => whether the page uses it now
     */
    private function policyTextsSayingIt(#[\SensitiveParameter] string $datum, PrivacyPolicyStateDTO $policy): array
    {
        $assembled = $policy->usesAssembled();

        return array_map(static fn (array $text): bool => $text[2], array_filter([
            PrivacyPolicyText::Applied->value => [$policy->appliedText, LegalTextKind::Assembled, $assembled],
            PrivacyPolicyText::Addendum->value => [$policy->addendum, LegalTextKind::Assembled, $assembled],
            PrivacyPolicyText::Own->value => [$policy->mode === PrivacyPolicyMode::Own ? '' : $policy->ownText, LegalTextKind::Own, false],
        ], fn (array $text): bool => $this->says($text[0], $datum, $text[1])));
    }

    private function says(string $text, #[\SensitiveParameter] string $datum, LegalTextKind $kind = LegalTextKind::Own): bool
    {
        return $text !== '' && (LegalDatumRedaction::find($text, $datum) !== [] || LegalDatumRedaction::find($this->renderer->render($text, $kind), $datum) !== []);
    }
}
