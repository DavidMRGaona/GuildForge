<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalVersionRedactionInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

final class LegalVersionRedactionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PAGE = 'politica-de-privacidad';

    private const string DATUM = 'ana.perez@ejemplo.org';

    private UserModel $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = UserModel::factory()->admin()->create();
    }

    private function redaction(): LegalVersionRedactionInterface
    {
        return $this->app->make(LegalVersionRedactionInterface::class);
    }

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
            'created_at' => now()->subDays(random_int(1, 5000)),
        ]);
    }

    /**
     * The newest version of the pages the test uses, with no datum: the one under test is never the latest of its page,
     * which is not covered.
     */
    private function newest(): void
    {
        foreach ([self::PAGE, 'aviso-legal'] as $page) {
            $this->version('<p>Sin datos</p>', $page)->forceFill(['created_at' => now()->addHour()])->save();
        }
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

    public function test_it_counts_before_it_covers_and_changes_nothing(): void
    {
        $this->newest();
        $one = $this->version('<p>Escriba a '.self::DATUM.'</p>');
        $this->version('<p>Otra vez '.self::DATUM.' y '.self::DATUM.'</p>', 'aviso-legal');
        $this->version('<p>Nada</p>');
        $this->settings()->set('legal_privacy_content', '<p>Hoy aún dice '.self::DATUM.'</p>');

        $preview = $this->redaction()->preview($this->admin->id, $one->id, self::DATUM);

        $this->assertSame(1, $preview->inVersion);
        $this->assertSame(1, $preview->inOtherVersions);
        $this->assertTrue($preview->inCurrentText);
        $this->assertStringContainsString(self::DATUM, (string) $this->reload($one)->content);
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }

    public function test_it_covers_the_version_in_everything_it_stores_and_keeps_only_the_day_and_the_account(): void
    {
        $this->newest();
        $one = $this->version('<p>Escriba a {{email}} o a '.self::DATUM.'</p>', rendered: '<p>Escriba a '.self::DATUM.' o a '.self::DATUM.'</p>');
        $other = $this->version('<p>Otra vez '.self::DATUM.'</p>');

        $result = $this->redaction()->cover($this->admin->id, $one->id, self::DATUM, everywhere: false);

        $this->assertSame(1, $result->versions);
        $one->refresh();
        $this->assertSame('<p>Escriba a {{email}} o a [dato retirado]</p>', $one->content);
        $this->assertSame('<p>Escriba a [dato retirado] o a [dato retirado]</p>', $one->rendered);
        $this->assertSame($this->admin->id, $one->redacted_by);
        $this->assertNotNull($one->redacted_at);
        $this->assertSame('00:00:00', $one->redacted_at->setTimezone(app(TimezoneServiceInterface::class)->displayTimezone())->format('H:i:s'));
        $this->assertSame('', $one->fingerprint, 'The fingerprint of what it said before goes with the datum');
        $this->assertStringContainsString(self::DATUM, (string) $this->reload($other)->content);
        $this->assertNull($this->reload($other)->redacted_at);
    }

    public function test_it_covers_every_version_that_says_it_when_asked(): void
    {
        $this->newest();
        $one = $this->version('<p>'.self::DATUM.'</p>');
        $other = $this->version('<p>Otra '.self::DATUM.'</p>', 'aviso-legal');
        $clean = $this->version('<p>Nada</p>', 'aviso-legal');

        $result = $this->redaction()->cover($this->admin->id, $one->id, self::DATUM, everywhere: true);

        $this->assertSame(2, $result->versions);
        $this->assertSame('<p>Otra [dato retirado]</p>', $this->reload($other)->content);
        $this->assertNull($this->reload($clean)->redacted_at);
    }

    public function test_one_version_that_cannot_be_covered_safely_stops_all_of_it(): void
    {
        $this->newest();
        $one = $this->version('<p>'.self::DATUM.'</p>');
        $unsafe = $this->version('<p><img src="https://ejemplo.org/'.self::DATUM.'.png" alt=""></p>', 'aviso-legal');

        $this->assertSame(LegalRedactionRefusal::UnsafePlace, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, $one->id, self::DATUM, everywhere: true)));

        $this->assertSame('<p>'.self::DATUM.'</p>', $this->reload($one)->content);
        $this->assertNull($this->reload($one)->redacted_at);
        $this->assertSame(1, LegalPageVersionModel::query()->whereKey($unsafe->id)->count());
    }

    public function test_a_datum_that_is_not_there_changes_nothing_and_says_so(): void
    {
        $this->newest();
        $one = $this->version('<p>Texto</p>');

        $this->assertSame(LegalRedactionRefusal::NotFound, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, $one->id, self::DATUM, everywhere: false)));
        $this->assertSame(LegalRedactionRefusal::NotFound, $this->refusal(fn () => $this->redaction()->preview($this->admin->id, $one->id, self::DATUM)));
        $this->assertNull($this->reload($one)->redacted_at);
    }

    public function test_it_refuses_an_unknown_version_a_short_datum_and_whoever_may_not(): void
    {
        $one = $this->version('<p>'.self::DATUM.'</p>');
        $editor = UserModel::factory()->editor()->create();

        $this->assertSame(LegalRedactionRefusal::VersionNotFound, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, (string) Str::uuid(), self::DATUM, everywhere: false)));
        $this->assertSame(LegalRedactionRefusal::TooShort, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, $one->id, 'ab', everywhere: false)));
        $this->assertSame(LegalRedactionRefusal::NotAllowed, $this->refusal(fn () => $this->redaction()->cover($editor->id, $one->id, self::DATUM, everywhere: false)));
        $this->assertSame(LegalRedactionRefusal::NotAllowed, $this->refusal(fn () => $this->redaction()->cover('not-an-account', $one->id, self::DATUM, everywhere: false)));
        $this->assertSame('<p>'.self::DATUM.'</p>', $this->reload($one)->content);
    }

    public function test_it_refuses_while_impersonating_in_any_mode(): void
    {
        $one = $this->version('<p>'.self::DATUM.'</p>');
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        $this->assertSame(LegalRedactionRefusal::Impersonating, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, $one->id, self::DATUM, everywhere: false)));
        $this->assertSame(LegalRedactionRefusal::Impersonating, $this->refusal(fn () => $this->redaction()->preview($this->admin->id, $one->id, self::DATUM)));
        $this->assertNull($this->reload($one)->redacted_at);
    }

    public function test_the_datum_is_never_written_in_the_logs(): void
    {
        $this->newest();
        $one = $this->version('<p>'.self::DATUM.'</p>');
        $messages = [];
        Log::listen(static function ($event) use (&$messages): void {
            $messages[] = $event->message.json_encode($event->context);
        });

        $this->redaction()->cover($this->admin->id, $one->id, self::DATUM, everywhere: false);

        $this->assertNotSame([], $messages);
        $this->assertStringNotContainsString(self::DATUM, implode("\n", $messages));
    }

    public function test_the_latest_version_of_a_page_is_not_covered_until_the_datum_is_out_of_the_text(): void
    {
        $versions = $this->app->make(LegalPageVersionsInterface::class);
        $with = new LegalPageSnapshotDTO('<p>Escriba a '.self::DATUM.'</p>', true);
        $without = new LegalPageSnapshotDTO('<p>Escriba a la asociación</p>', true);
        $this->settings()->set('legal_privacy_content', $with->content);
        $this->settings()->set('legal_privacy_published', '1');
        $versions->recordChange(self::PAGE, new LegalPageSnapshotDTO('', false), $with, $this->admin->id);
        $first = LegalPageVersionModel::query()->firstOrFail();

        $this->assertSame(LegalRedactionRefusal::LatestVersion, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, $first->id, self::DATUM, everywhere: false)));
        $this->assertSame(LegalRedactionRefusal::LatestVersion, $this->refusal(fn () => $this->redaction()->preview($this->admin->id, $first->id, self::DATUM)));
        $this->assertNull($this->reload($first)->redacted_at);

        // The datum is taken out of the text: a new version is kept and the old one can be covered
        $this->settings()->set('legal_privacy_content', $without->content);
        $versions->recordChange(self::PAGE, $with, $without, $this->admin->id);
        $this->redaction()->cover($this->admin->id, $first->id, self::DATUM, everywhere: false);

        $this->assertSame('<p>Escriba a [dato retirado]</p>', $this->reload($first)->content);
        $this->assertFalse($versions->reviewCurrent(self::PAGE), 'Covering a datum makes no version in the daily review');
        $this->assertSame(2, LegalPageVersionModel::query()->count());
    }

    public function test_covering_everywhere_covers_what_it_can_leaves_the_latest_of_each_page_and_says_where_it_still_is(): void
    {
        $old = $this->version('<p>'.self::DATUM.'</p>');
        $this->version('<p>Nada</p>')->forceFill(['created_at' => now()->addHour()])->save();
        $sameOld = $this->version('<p>Antes '.self::DATUM.'</p>', 'aviso-legal');
        $latest = $this->version('<p>'.self::DATUM.'</p>', 'aviso-legal');
        $latest->forceFill(['created_at' => now()->addHour()])->save();
        $sameOld->forceFill(['created_at' => now()->subYears(20)])->save();
        $this->version('<p>Nada</p>', 'aviso-legal')->forceFill(['created_at' => now()->subYears(21)])->save();

        $preview = $this->redaction()->preview($this->admin->id, $old->id, self::DATUM);

        $this->assertSame(1, $preview->inOtherVersions, 'Only the old one of the other page can be covered');
        $this->assertSame(['aviso-legal'], $preview->stillIn);

        $result = $this->redaction()->cover($this->admin->id, $old->id, self::DATUM, everywhere: true);

        $this->assertSame(2, $result->versions);
        $this->assertSame(['aviso-legal'], $result->stillIn);
        $this->assertSame('<p>[dato retirado]</p>', $this->reload($old)->content);
        $this->assertSame('<p>Antes [dato retirado]</p>', $this->reload($sameOld)->content);
        $this->assertStringContainsString(self::DATUM, $this->reload($latest)->content, 'The last version says what the page says now');
        $this->assertNull($this->reload($latest)->redacted_at);
    }

    public function test_covering_everywhere_names_every_page_that_keeps_it_in_the_order_of_the_pages(): void
    {
        $old = $this->version('<p>'.self::DATUM.'</p>');
        $this->version('<p>'.self::DATUM.'</p>')->forceFill(['created_at' => now()->addHour()])->save();
        $this->version('<p>'.self::DATUM.'</p>', 'aviso-legal')->forceFill(['created_at' => now()->addHour()])->save();
        $this->version('<p>'.self::DATUM.'</p>', 'terminos-y-condiciones');

        $result = $this->redaction()->cover($this->admin->id, $old->id, self::DATUM, everywhere: true);

        $this->assertSame(['politica-de-privacidad', 'aviso-legal', 'terminos-y-condiciones'], $result->stillIn);
        $this->assertSame(1, $result->versions);
    }

    public function test_the_preview_shows_a_bit_of_text_and_says_when_a_place_cuts_a_word(): void
    {
        $this->newest();
        $version = $this->version('<p>Escriba a mariana@ejemplo.org o a ana@ejemplo.org, gracias.</p>');

        $preview = $this->redaction()->preview($this->admin->id, $version->id, 'ana@ejemplo.org');

        $this->assertSame(2, $preview->inVersion);
        $this->assertCount(2, $preview->snippets);
        $this->assertSame('ana@ejemplo.org', $preview->snippets[0]->match);
        $this->assertStringEndsWith('mari', $preview->snippets[0]->before);
        $this->assertTrue($preview->snippets[0]->cutsWord);
        $this->assertFalse($preview->snippets[1]->cutsWord);
        $this->assertSame(1, $preview->wordCuts);
    }

    public function test_what_is_shown_is_never_stored_nor_logged(): void
    {
        $this->newest();
        $version = $this->version('<p>Escriba a '.self::DATUM.' hoy mismo</p>');
        $messages = [];
        Log::listen(static function ($event) use (&$messages): void {
            $messages[] = $event->message.json_encode($event->context);
        });

        $this->redaction()->preview($this->admin->id, $version->id, self::DATUM);
        $this->redaction()->cover($this->admin->id, $version->id, self::DATUM, everywhere: false);

        $this->assertStringNotContainsString('hoy mismo', implode("\n", $messages));
        $this->assertStringNotContainsString(self::DATUM, implode("\n", $messages));
        $this->assertStringNotContainsString('hoy mismo', (string) LegalPageVersionModel::query()->whereKey($version->id)->value('fingerprint'));
    }

    public function test_it_needs_both_permissions_in_the_service_itself(): void
    {
        $this->newest();
        $one = $this->version('<p>'.self::DATUM.'</p>');

        foreach ([['privacy.manage' => false, 'pages.manage' => true], ['privacy.manage' => true, 'pages.manage' => false], ['privacy.manage' => false, 'pages.manage' => false]] as $grants) {
            $authorization = Mockery::mock(AuthorizationServiceInterface::class);
            $authorization->shouldReceive('can')->andReturnUsing(static fn (mixed $user, string $permission): bool => $grants[$permission] ?? false);
            $this->app->instance(AuthorizationServiceInterface::class, $authorization);

            $this->assertSame(LegalRedactionRefusal::NotAllowed, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, $one->id, self::DATUM, everywhere: false)));
            $this->assertSame(LegalRedactionRefusal::NotAllowed, $this->refusal(fn () => $this->redaction()->preview($this->admin->id, $one->id, self::DATUM)));
            $this->assertNull($this->reload($one)->redacted_at);
        }
    }

    public function test_versions_that_cannot_say_it_are_told_apart_without_reading_them_tag_by_tag(): void
    {
        $this->newest();
        $other = 'otro.dato@ejemplo.org';
        $long = str_repeat('<p>Tratamos sus datos para la gestión de la asociación y no los cedemos a nadie. <strong>Más</strong> texto &amp; más texto.</p>', 400);
        $main = $this->version($long.'<p>Escriba a '.self::DATUM.' o a '.$other.'</p>');

        for ($i = 0; $i < 40; $i++) {
            $this->version($long.'<p>Escriba a '.$other.'</p>');
        }

        // The same 40 long versions, once where none of them says the datum and once where all of them do: the first costs
        // a fraction of the second, whatever the speed of the machine, because those that cannot say it are not read
        $started = microtime(true);
        $without = $this->redaction()->preview($this->admin->id, $main->id, self::DATUM);
        $quick = microtime(true) - $started;

        $started = microtime(true);
        $with = $this->redaction()->preview($this->admin->id, $main->id, $other);
        $slow = microtime(true) - $started;

        $this->assertSame(0, $without->inOtherVersions);
        $this->assertSame(40, $with->inOtherVersions);
        $this->assertLessThan($slow / 2, $quick);
    }

    public function test_covering_in_many_long_versions_stays_in_one_transaction_and_covers_them_all(): void
    {
        $this->newest();
        $long = str_repeat('<p>Tratamos sus datos para la gestión de la asociación.</p>', 100);
        $main = $this->version($long.'<p>Escriba a '.self::DATUM.'</p>');
        $others = [];

        for ($i = 0; $i < 12; $i++) {
            $others[] = $this->version($long.'<p>Escriba a '.self::DATUM.'</p>');
        }

        $result = $this->redaction()->cover($this->admin->id, $main->id, self::DATUM, everywhere: true);

        $this->assertSame(13, $result->versions);
        $this->assertSame([], $result->stillIn);

        foreach ($others as $version) {
            $this->assertStringNotContainsString(self::DATUM, $this->reload($version)->content);
        }
    }

    public function test_a_version_with_the_datum_where_it_cannot_be_covered_is_refused_and_never_marked(): void
    {
        $this->newest();
        $version = $this->version('<p>Texto</p><script>var a = "'.self::DATUM.'";</script>');

        $this->assertSame(LegalRedactionRefusal::UnsafePlace, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, $version->id, self::DATUM, everywhere: false)));
        $this->assertSame(LegalRedactionRefusal::UnsafePlace, $this->refusal(fn () => $this->redaction()->preview($this->admin->id, $version->id, self::DATUM)));
        $this->assertNull($this->reload($version)->redacted_at);
        $this->assertStringContainsString(self::DATUM, $this->reload($version)->content);
    }

    public function test_it_covers_the_datum_in_another_case_in_both_texts(): void
    {
        $this->newest();
        $version = $this->version('<p>Escriba a '.strtoupper(self::DATUM).'</p>', rendered: '<p>Escriba a <a href="mailto:'.rawurlencode(self::DATUM).'">'.self::DATUM.'</a></p>');

        $this->redaction()->cover($this->admin->id, $version->id, self::DATUM, everywhere: false);

        $this->assertSame('<p>Escriba a [dato retirado]</p>', $this->reload($version)->content);
        $this->assertSame('<p>Escriba a <a>[dato retirado]</a></p>', $this->reload($version)->rendered);
    }

    public function test_a_second_covering_keeps_the_first_day(): void
    {
        $this->newest();
        $one = $this->version('<p>Uno '.self::DATUM.' y Calle Mayor 1</p>');
        $this->redaction()->cover($this->admin->id, $one->id, self::DATUM, everywhere: false);
        $first = $this->reload($one)->redacted_at;
        $this->travel(3)->days();

        $this->redaction()->cover($this->admin->id, $one->id, 'Calle Mayor 1', everywhere: false);

        $this->assertEquals($first, $this->reload($one)->redacted_at);
        $this->assertSame('<p>Uno [dato retirado] y [dato retirado]</p>', $this->reload($one)->content);
    }

    private function reload(LegalPageVersionModel $version): LegalPageVersionModel
    {
        return LegalPageVersionModel::query()->findOrFail($version->id);
    }

    public function test_a_number_stuck_to_other_digits_is_refused_and_nothing_changes_anywhere(): void
    {
        $this->newest();
        $clean = $this->version('<p>Teléfono 600 000 000.</p>');
        $glued = $this->version('<p>Expediente 6000000001.</p>');

        $this->assertSame(LegalRedactionRefusal::AmbiguousNumber, $this->refusal(fn () => $this->redaction()->preview($this->admin->id, $glued->id, '600 000 000')), 'The person is told before confirming');
        $this->assertSame(LegalRedactionRefusal::AmbiguousNumber, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, $glued->id, '600 000 000', everywhere: false)));
        $this->assertSame(LegalRedactionRefusal::AmbiguousNumber, $this->refusal(fn () => $this->redaction()->cover($this->admin->id, $clean->id, '600 000 000', everywhere: true)), 'One version that cannot be covered safely stops all of it');
        $this->assertSame('<p>Teléfono 600 000 000.</p>', $this->reload($clean)->content);
        $this->assertSame('<p>Expediente 6000000001.</p>', $this->reload($glued)->content);
        $this->assertNull($this->reload($glued)->redacted_at);

        // Typing the whole number covers it
        $this->redaction()->cover($this->admin->id, $glued->id, '6000000001', everywhere: false);
        $this->assertSame('<p>Expediente [dato retirado].</p>', $this->reload($glued)->content);
    }
}
