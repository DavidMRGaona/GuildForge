<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalDatumGroupDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalVersionRedactionInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Legal\Enums\LegalDatumPlaceKind;
use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use App\Infrastructure\Legal\History\LegalVersionRedaction;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionCoveringModel;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class LegalVersionRedactionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PAGE = 'politica-de-privacidad';

    private const string DATUM = 'ana.perez@ejemplo.org';

    private UserModel $admin;

    private int $age = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = UserModel::factory()->admin()->create();
    }

    private function redaction(): LegalVersionRedactionInterface
    {
        return $this->app->make(LegalVersionRedactionInterface::class);
    }

    /** Each one is older than the one before */
    private function version(string $content, string $page = self::PAGE, ?string $rendered = null): LegalPageVersionModel
    {
        return LegalPageVersionModel::query()->create([
            'id' => (string) Str::uuid7(),
            'page' => $page,
            'kind' => 'own',
            'reason' => 'saved',
            'content' => $content,
            'rendered' => $rendered ?? $content,
            'published' => true,
            'fingerprint' => str_repeat('a', 64),
            'changed_by' => null,
            'created_at' => now()->subDays(++$this->age),
        ]);
    }

    /** The newest version of the pages the test uses, with no datum: the latest of a page is never covered */
    private function newest(): void
    {
        foreach ([self::PAGE, 'aviso-legal'] as $page) {
            $this->version('<p>Sin datos</p>', $page);
        }
    }

    /**
     * @return list<LegalDatumGroupDTO>
     */
    private function phrases(string $datum = self::DATUM): array
    {
        return $this->redaction()->search($this->admin->id, $datum)->groups;
    }

    /**
     * @return array<string, list<string>>
     */
    private function placesOf(LegalDatumGroupDTO ...$groups): array
    {
        return array_merge_recursive(...array_map(static fn (LegalDatumGroupDTO $group): array => array_map(static fn (array $version): array => $version['places'], $group->versions), array_values($groups)));
    }

    private function refusal(callable $call): LegalRedactionRefusal
    {
        try {
            $call();
        } catch (LegalRedactionRefusedException $exception) {
            return $exception->reason;
        }

        $this->fail('It should refuse');
    }

    private function reload(LegalPageVersionModel $version): LegalPageVersionModel
    {
        return LegalPageVersionModel::query()->findOrFail($version->id);
    }

    public function test_every_place_of_every_page_is_shown_and_nothing_changes(): void
    {
        $this->newest();
        $one = $this->version('<p>Escriba a '.self::DATUM.' o a <a href="mailto:'.self::DATUM.'">esta dirección</a></p>');
        $this->version('<p>Otra '.self::DATUM.'</p>', 'aviso-legal');

        $groups = $this->phrases();

        $this->assertSame([[self::PAGE, 'text'], [self::PAGE, 'link'], ['aviso-legal', 'text']], array_map(static fn (LegalDatumGroupDTO $group): array => [$group->page, $group->kind->value], $groups));
        $this->assertSame(['Escriba a ', self::DATUM, ' o a esta dirección'], [$groups[0]->before, $groups[0]->match, $groups[0]->after]);
        $this->assertSame('mailto:'.self::DATUM, $groups[1]->match);
        $this->assertSame([$one->id], array_keys($groups[0]->versions));
        $this->assertStringContainsString(self::DATUM, $this->reload($one)->content);
        $this->assertSame(str_repeat('a', 64), $this->reload($one)->fingerprint);
    }

    /** With more than three places, they are all there (M1) */
    public function test_no_place_is_left_out_of_the_list(): void
    {
        $this->newest();
        $this->version(implode('', array_map(static fn (int $number): string => "<p>Sitio {$number}: ".self::DATUM.'</p>', range(1, 40))));

        $this->assertCount(40, $this->phrases());
    }

    public function test_equal_phrases_are_one_group_and_are_covered_at_once(): void
    {
        $this->newest();
        $versions = array_map(fn (int $number): LegalPageVersionModel => $this->version('<p>Escriba a '.self::DATUM."</p><p>Texto {$number}</p>"), range(1, 12));

        $groups = $this->phrases();
        $this->assertCount(1, $groups);
        $this->assertCount(12, $groups[0]->versions);

        $result = $this->redaction()->cover($this->admin->id, self::DATUM, $this->placesOf(...$groups));

        $this->assertSame([12, 12], [$result->places, $result->versions]);
        $this->assertSame('<p>Escriba a [dato retirado]</p><p>Texto 12</p>', $this->reload($versions[11])->content);
        $this->assertSame([], $this->phrases());
    }

    /** Two equal paragraphs of a version are two places: each one is counted and covered */
    public function test_two_equal_paragraphs_are_two_places(): void
    {
        $this->newest();
        $one = $this->version('<p>Escriba a '.self::DATUM.'</p><p>Escriba a '.self::DATUM.'</p>');
        $groups = $this->phrases();

        $this->assertCount(1, $groups);
        $this->assertSame(2, $groups[0]->places());
        $places = $groups[0]->versions[$one->id]['places'];
        $this->assertCount(2, array_unique($places));

        $this->redaction()->cover($this->admin->id, self::DATUM, [$one->id => [$places[1]]]);
        $this->assertSame('<p>Escriba a '.self::DATUM.'</p><p>Escriba a [dato retirado]</p>', $this->reload($one)->content);
    }

    /** The bit shown is the same, the paragraphs are not: they can be told apart and marked apart */
    public function test_paragraphs_of_a_version_that_only_differ_further_away_are_rows_apart(): void
    {
        $this->newest();
        $filler = str_repeat('relleno igual ', 12);
        $text = "<p>Demandado: {$filler}Ana {$filler}</p><p>Demandante: {$filler}Ana {$filler}</p>";
        $one = $this->version($text);
        $this->version($text);
        $this->version("<p>Demandado: {$filler}Ana {$filler}</p>", 'aviso-legal');
        $this->version("<p>Demandada: {$filler}Ana {$filler}</p>", 'aviso-legal');

        $groups = $this->phrases('Ana');

        $this->assertCount(3, $groups);
        $this->assertStringStartsWith('Demandado: ', $groups[0]->before);
        $this->assertStringStartsWith('Demandante: ', $groups[1]->before);
        $this->assertSame([2, 2], [count($groups[0]->versions), count($groups[1]->versions)]);
        // Never both in one version: one row, as short as any other
        $this->assertStringStartsWith('…', $groups[2]->before);
        $this->assertCount(2, $groups[2]->versions);

        $this->redaction()->cover($this->admin->id, 'Ana', $this->placesOf($groups[1]));
        $this->assertSame("<p>Demandado: {$filler}Ana {$filler}</p><p>Demandante: {$filler}[dato retirado] {$filler}</p>", $this->reload($one)->content);
    }

    public function test_links_to_one_address_with_another_text_are_rows_apart(): void
    {
        $this->newest();
        $this->version('<p><a href="mailto:'.self::DATUM.'">Secretaría</a> y <a href="mailto:'.self::DATUM.'">Presidencia</a></p>');

        $this->assertSame(['Secretaría', 'Presidencia'], array_map(static fn (LegalDatumGroupDTO $group): ?string => $group->linkText, $this->phrases()));
    }

    /** They read the same, address cut included, and are two all the same */
    public function test_two_long_addresses_that_only_differ_at_the_end_are_two_rows(): void
    {
        $this->newest();
        $long = 'https://ejemplo.org/ana/'.str_repeat('x', 900);
        $one = $this->version("<p><a href=\"{$long}1\">Ficha</a></p><p><a href=\"{$long}2\">Ficha</a></p>");
        $groups = $this->phrases('Ana');

        $this->assertCount(2, $groups);
        $this->assertSame($groups[0]->match, $groups[1]->match);
        $this->assertNotSame($groups[0]->id, $groups[1]->id);

        $this->redaction()->cover($this->admin->id, 'Ana', $this->placesOf($groups[1]));
        $this->assertSame("<p><a href=\"{$long}1\">Ficha</a></p><p><a>Ficha</a></p>", $this->reload($one)->content);
    }

    /** What nobody marked stays, also where the datum is a piece of other words (A2) */
    public function test_only_what_is_marked_changes(): void
    {
        $this->newest();
        $one = $this->version('<p>Escriba a Ana.</p><p>La ciudadana Ana, la semana que viene</p>');
        $other = $this->version('<p>La ventana de Triana <a href="/guia-ciudadana">guía</a></p>', 'aviso-legal');
        $groups = $this->phrases('Ana');

        $this->assertCount(7, $groups);
        $this->redaction()->cover($this->admin->id, 'Ana', $this->placesOf($groups[0]));

        $this->assertSame('<p>Escriba a [dato retirado].</p><p>La ciudadana Ana, la semana que viene</p>', $this->reload($one)->content);
        $this->assertSame($this->reload($one)->content, $this->reload($one)->rendered);
        $this->assertSame($other->content, $this->reload($other)->content);
        $this->assertSame(str_repeat('a', 64), $this->reload($other)->fingerprint);
        $this->assertNull($this->reload($other)->redacted_at);
    }

    public function test_a_place_is_covered_in_the_two_texts_and_one_only_in_one_of_them_is_apart(): void
    {
        $this->newest();
        $one = $this->version('<p>{{nombre}}: '.self::DATUM.'. Contacto: {{email}}</p>', rendered: '<p>Club: '.self::DATUM.'. Contacto: '.self::DATUM.'</p>');
        $groups = $this->phrases();

        $this->assertCount(2, $groups);
        $this->assertSame('{{nombre}}: '.self::DATUM.'. Contacto: {{email}}', $groups[0]->asWritten);
        $this->assertNull($groups[0]->onlyIn);
        $this->assertSame('shown', $groups[1]->onlyIn);

        $this->redaction()->cover($this->admin->id, self::DATUM, $this->placesOf($groups[0]));

        $this->assertSame('<p>{{nombre}}: [dato retirado]. Contacto: {{email}}</p>', $this->reload($one)->content);
        $this->assertSame('<p>Club: [dato retirado]. Contacto: '.self::DATUM.'</p>', $this->reload($one)->rendered);
    }

    public function test_the_latest_version_is_shown_and_is_never_covered(): void
    {
        $latest = $this->version('<p>Hoy '.self::DATUM.'</p>');
        $this->version('<p>Ayer '.self::DATUM.'</p>');
        $groups = $this->phrases();

        $this->assertSame([true, false], array_map(static fn (LegalDatumGroupDTO $group): bool => $group->latest, $groups));
        $this->assertSame([false, true], array_map(static fn (LegalDatumGroupDTO $group): bool => $group->canBeCovered(), $groups));
        $this->assertSame(LegalRedactionRefusal::Changed, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, self::DATUM, $this->placesOf(...$groups))));
        $this->assertSame('<p>Hoy '.self::DATUM.'</p>', $this->reload($latest)->content);
        $this->assertSame(0, LegalPageVersionCoveringModel::query()->count());
    }

    public function test_the_text_of_the_editor_is_told_when_no_latest_version_says_it(): void
    {
        $this->newest();
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Hoy aún dice '.self::DATUM.'</p>');

        $this->assertSame([self::PAGE], $this->redaction()->search($this->admin->id, self::DATUM)->inEditor);

        // Also when the page does not show it
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Hoy</p><!-- '.self::DATUM.' -->');
        $this->assertSame([self::PAGE], $this->redaction()->search($this->admin->id, self::DATUM)->inEditor);

        // Or when only a label filled in says it
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_privacy_content', '<p>Escriba a {{email}}</p>');
        $this->assertSame([], $this->redaction()->search($this->admin->id, self::DATUM)->inEditor);
        $settings->set('legal_entity_email', self::DATUM);
        $this->assertSame([self::PAGE], $this->redaction()->search($this->admin->id, self::DATUM)->inEditor);
    }

    public function test_a_place_that_cannot_be_covered_is_shown_and_does_not_stop_the_others(): void
    {
        $this->newest();
        $one = $this->version('<p>'.self::DATUM.'<img src="https://ejemplo.org/'.self::DATUM.'.png" alt=""></p>');
        $groups = $this->phrases();

        $this->assertSame([LegalDatumPlaceKind::Text, LegalDatumPlaceKind::Unsafe], array_map(static fn (LegalDatumGroupDTO $group): LegalDatumPlaceKind => $group->kind, $groups));
        $this->assertSame(LegalRedactionRefusal::Changed, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, self::DATUM, $this->placesOf(...$groups))));

        $this->redaction()->cover($this->admin->id, self::DATUM, $this->placesOf($groups[0]));
        $this->assertSame('<p>[dato retirado]<img src="https://ejemplo.org/'.self::DATUM.'.png" alt=""></p>', $this->reload($one)->content);
    }

    /** What is confirmed is what was shown (A1), or nothing changes anywhere */
    public function test_when_anything_is_not_what_was_shown_nothing_changes(): void
    {
        $this->newest();
        $one = $this->version('<p>Uno '.self::DATUM.'</p>');
        $two = $this->version('<p>Dos '.self::DATUM.'</p>');
        $same = $this->version('<p>Dos '.self::DATUM.'</p>');
        $chosen = $this->placesOf(...$this->phrases());
        $key = config('app.key');
        $cover = fn (array $places, string $datum = self::DATUM) => $this->refusal(fn () => $this->redaction()->cover($this->admin->id, $datum, $places));

        $this->assertSame(LegalRedactionRefusal::NothingMarked, $cover([]));
        $this->assertSame(LegalRedactionRefusal::NothingMarked, $cover([$one->id => []]));
        $this->assertSame(LegalRedactionRefusal::Changed, $cover($chosen, 'Uno'));
        $this->assertSame(LegalRedactionRefusal::Changed, $cover([$one->id => $chosen[$two->id]]));
        $this->assertSame(LegalRedactionRefusal::Changed, $cover([$same->id => $chosen[$two->id]]));
        $this->assertSame(LegalRedactionRefusal::Changed, $cover([$one->id => ['forged']]));
        $this->assertSame(LegalRedactionRefusal::Changed, $cover([$one->id => [...$chosen[$one->id], ...$chosen[$one->id]]]));
        $this->assertSame(LegalRedactionRefusal::Changed, $cover([...$chosen, (string) Str::uuid7() => ['x']]));
        $this->assertSame(LegalRedactionRefusal::Changed, $cover([...$chosen, 'not-an-id' => ['x']]));

        // Made with the site's own key: nobody else can make one
        config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
        $this->assertSame(LegalRedactionRefusal::Changed, $cover([$one->id => $chosen[$one->id]]));
        config(['app.key' => $key]);

        // The words around it are others: what was shown is not there any more, though the datum is in the same bytes
        $two->forceFill(array_fill_keys(['content', 'rendered'], '<p>Dos '.self::DATUM.' más</p>'))->save();
        $this->assertSame(LegalRedactionRefusal::Changed, $cover($chosen));

        $this->assertSame('<p>Uno '.self::DATUM.'</p>', $this->reload($one)->content);
        $this->assertSame(0, LegalPageVersionCoveringModel::query()->count());
    }

    /** A failure halfway through the writing leaves everything as it was, and says nothing of the datum */
    public function test_a_failure_in_the_middle_undoes_all_of_it(): void
    {
        $this->newest();
        $versions = [$this->version('<p>Uno '.self::DATUM.'</p>'), $this->version('<p>Dos '.self::DATUM.'</p>')];
        $chosen = $this->placesOf(...$this->phrases());
        $saved = 0;
        LegalPageVersionModel::saved(static function () use (&$saved): void {
            if (++$saved === 2) {
                throw new RuntimeException('It broke with '.self::DATUM);
            }
        });
        $log = Log::spy();

        $this->assertSame(LegalRedactionRefusal::Unavailable, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, self::DATUM, $chosen)));

        $this->assertSame(2, $saved);

        foreach ($versions as $version) {
            $this->assertSame($version->content, $this->reload($version)->content);
            $this->assertNull($this->reload($version)->redacted_at);
        }

        $this->assertSame(0, LegalPageVersionCoveringModel::query()->count());
        $log->shouldHaveReceived('warning')->once()->with('A datum of the legal pages could not be covered', ['actor_id' => $this->admin->id, 'exception' => RuntimeException::class]);
        $log->shouldNotHaveReceived('info');
    }

    /** Every time is noted, not only the first one (M8) */
    public function test_each_time_keeps_the_day_and_the_account_and_never_what_it_said(): void
    {
        $this->newest();
        $one = $this->version('<p>'.self::DATUM.' y Calle Mayor 3</p>');
        $second = UserModel::factory()->admin()->create();
        $log = Log::spy();

        $this->redaction()->cover($this->admin->id, self::DATUM, $this->placesOf(...$this->phrases()));
        $this->travel(3)->days();
        $this->redaction()->cover($second->id, 'Calle Mayor 3', $this->placesOf(...$this->phrases('Calle Mayor 3')));

        $coverings = LegalPageVersionCoveringModel::query()->where('version_id', $one->id)->orderBy('covered_at')->get()->all();
        $this->assertSame([$this->admin->id, $second->id], array_column($coverings, 'covered_by'));
        $this->assertSame(3.0, $coverings[0]->covered_at->diffInDays($coverings[1]->covered_at));
        $this->assertSame('00:00:00', $coverings[0]->covered_at->setTimezone(app(TimezoneServiceInterface::class)->displayTimezone())->format('H:i:s'));
        $this->assertTrue($this->reload($one)->redacted_at?->equalTo($coverings[1]->covered_at));
        $this->assertSame('', $this->reload($one)->fingerprint, 'What it was made of had the datum');
        $this->assertStringNotContainsString('ana', strtolower((string) json_encode($coverings)));
        $log->shouldHaveReceived('info')->with('A datum was covered in versions of the legal pages', ['actor_id' => $this->admin->id, 'versions' => 1, 'places' => 1])->once();
    }

    public function test_covering_an_old_version_makes_no_version_in_the_daily_review(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Ahora</p>');
        $versions = $this->app->make(LegalPageVersionsInterface::class);
        $this->assertTrue($versions->reviewCurrent(self::PAGE));
        $this->version('<p>'.self::DATUM.'</p>');

        $this->redaction()->cover($this->admin->id, self::DATUM, $this->placesOf(...$this->phrases()));

        $this->assertFalse($versions->reviewCurrent(self::PAGE));
        $this->assertSame(2, LegalPageVersionModel::query()->count());
    }

    public function test_each_permission_is_asked_for_in_both_steps(): void
    {
        $this->newest();
        $this->version('<p>'.self::DATUM.'</p>');
        $chosen = $this->placesOf(...$this->phrases());

        foreach (['privacy.manage', 'pages.manage'] as $missing) {
            $authorization = Mockery::mock(AuthorizationServiceInterface::class);
            $authorization->shouldReceive('can')->andReturnUsing(static fn (UserModel $user, string $permission): bool => $permission !== $missing);
            $this->app->instance(AuthorizationServiceInterface::class, $authorization);

            $this->assertSame(LegalRedactionRefusal::NotAllowed, $this->refusal(fn () => $this->redaction()->search($this->admin->id, self::DATUM)));
            $this->assertSame(LegalRedactionRefusal::NotAllowed, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, self::DATUM, $chosen)));
        }

        $this->assertSame(LegalRedactionRefusal::NotAllowed, $this->refusal(fn () => $this->redaction()->cover('not-an-account', self::DATUM, $chosen)));
    }

    public function test_nothing_is_looked_for_nor_covered_while_impersonating(): void
    {
        $this->newest();
        $one = $this->version('<p>'.self::DATUM.'</p>');
        $chosen = $this->placesOf(...$this->phrases());
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        $this->assertSame(LegalRedactionRefusal::Impersonating, $this->refusal(fn () => $this->redaction()->search($this->admin->id, self::DATUM)));
        $this->assertSame(LegalRedactionRefusal::Impersonating, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, self::DATUM, $chosen)));
        $this->assertStringContainsString(self::DATUM, $this->reload($one)->content);
    }

    public function test_a_datum_in_too_many_places_is_refused_instead_of_showing_only_some(): void
    {
        $this->newest();
        $this->version(implode('', array_map(static fn (int $number): string => "<p>La ley {$number}</p>", range(1, 301))));

        $this->assertSame(LegalRedactionRefusal::TooManyPlaces, $this->refusal(fn () => $this->redaction()->search($this->admin->id, 'ley')));
    }

    public function test_one_phrase_in_too_many_places_is_refused_too(): void
    {
        $this->newest();
        $this->version(str_repeat('<p>La ley</p>', LegalVersionRedaction::MAX_PLACES));
        $this->assertCount(1, $this->phrases('ley'));

        $this->version('<p>La ley</p>');
        $this->assertSame(LegalRedactionRefusal::TooManyPlaces, $this->refusal(fn () => $this->redaction()->search($this->admin->id, 'ley')));
    }

    /**
     * @return array<string, array{string, list<string>, list<string>, array<string, bool>}> the mode, which texts say it, the pages told and the texts told
     */
    public static function policyTexts(): array
    {
        return [
            'the section, in use' => ['assembled', ['addendum'], [], ['addendum' => true]],
            'the applied policy, in use' => ['assembled', ['applied'], [], ['applied' => true]],
            'the own text, left aside' => ['assembled', ['content'], [], ['own' => false]],
            'the own text, in use' => ['own', ['content'], [self::PAGE], []],
            'the assembled ones, left aside' => ['own', ['applied', 'addendum'], [], ['applied' => false, 'addendum' => false]],
            'all of them' => ['own', ['content', 'applied', 'addendum'], [self::PAGE], ['applied' => false, 'addendum' => false]],
        ];
    }

    /**
     * @param  list<string>  $saying
     * @param  list<string>  $pages
     * @param  array<string, bool>  $texts
     */
    #[DataProvider('policyTexts')]
    public function test_it_tells_which_of_the_texts_of_the_policy_say_it_and_whether_the_page_uses_them(string $mode, array $saying, array $pages, array $texts): void
    {
        $this->newest();
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_privacy_mode', $mode);

        foreach (['content', 'applied', 'addendum'] as $text) {
            $settings->set('legal_privacy_'.$text, '<p>'.(in_array($text, $saying, true) ? self::DATUM : 'Nada').'</p>');
        }

        $search = $this->redaction()->search($this->admin->id, self::DATUM);

        $this->assertSame($pages, $search->inEditor);
        $this->assertSame($texts, $search->policyTexts);
        $this->assertSame($mode === 'assembled', $search->policyIsAssembled);
    }

    public function test_a_label_filled_in_counts_in_the_applied_policy_too(): void
    {
        $this->newest();
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_privacy_applied', '<p>Escriba a {{email}}</p>');
        $settings->set('legal_entity_email', self::DATUM);

        $this->assertSame(['applied' => true], $this->redaction()->search($this->admin->id, self::DATUM)->policyTexts);
    }

    public function test_an_own_text_kept_before_replacing_it_is_never_the_latest_and_can_be_covered(): void
    {
        $shown = $this->version('<p>Lo que enseña la página: '.self::DATUM.'</p>');
        $kept = $this->version('<p>Borrador '.self::DATUM.'</p>');
        $kept->forceFill(['reason' => 'replaced', 'created_at' => now()])->save();

        $groups = $this->phrases();
        $covering = array_values(array_filter($groups, static fn (LegalDatumGroupDTO $group): bool => $group->canBeCovered()));
        $this->assertCount(2, $groups);
        $this->assertCount(1, $covering);
        $this->redaction()->cover($this->admin->id, self::DATUM, $this->placesOf($covering[0]));

        $this->assertSame('<p>Borrador [dato retirado]</p>', $this->reload($kept)->content);
        $this->assertStringContainsString(self::DATUM, $this->reload($shown)->content);
    }
}
