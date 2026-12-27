<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalDatumGroupDTO;
use App\Application\Legal\DTOs\LegalDatumSearchDTO;
use App\Application\Legal\Services\LegalVersionRedactionInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Legal\Enums\LegalDatumPlaceKind;
use App\Domain\Legal\Enums\LegalRedactionRefusal;
use App\Domain\Legal\Exceptions\LegalRedactionRefusedException;
use App\Filament\Pages\Settings\LegalDatumCovering;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\TestCase;

final class LegalDatumCoveringTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    private const string TEXTS = 'filament.pages.legal.history.redaction.';

    private const string DATUM = 'ana@ejemplo.org';

    private UserModel $admin;

    private int $age = 0;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        Filament::setCurrentPanel('admin');
        $this->admin = UserModel::factory()->admin()->create();
        $this->actingAs($this->admin);
    }

    /** Each one is older than the one before */
    private function version(string $content, string $page = 'politica-de-privacidad'): LegalPageVersionModel
    {
        return LegalPageVersionModel::query()->create([
            'id' => (string) Str::uuid7(), 'page' => $page, 'kind' => 'own', 'reason' => 'saved', 'content' => $content,
            'rendered' => $content, 'published' => true, 'fingerprint' => str_repeat('a', 64), 'changed_by' => null,
            'created_at' => now()->subDays(++$this->age),
        ]);
    }

    private function text(LegalPageVersionModel $version): string
    {
        return LegalPageVersionModel::query()->findOrFail($version->id)->content;
    }

    /**
     * @return Testable<LegalDatumCovering>
     */
    private function searching(string $datum = self::DATUM): Testable
    {
        return Livewire::test(LegalDatumCovering::class)->set('data.datum', $datum)->call('search');
    }

    /**
     * @param  Testable<LegalDatumCovering>  $page
     */
    private function groupWith(Testable $page, string $before): string
    {
        return (string) array_find_key($page->get('found')['groups'], static fn (array $group): bool => str_starts_with($group['before'].$group['match'], $before));
    }

    private function refusal(LegalRedactionRefusal $reason, string $title = 'not_covered'): Notification
    {
        return Notification::make()->danger()->title(__(self::TEXTS.$title))->body(LegalRedactionRefusedException::because($reason)->userMessage())->persistent();
    }

    public function test_only_who_has_both_permissions_gets_in(): void
    {
        $this->get(LegalDatumCovering::getUrl())->assertOk();

        foreach ([['pages.manage'], []] as $permissions) {
            $this->actingAs($this->editorWithPermissions(['admin.access', ...$permissions]));
            $this->get(LegalDatumCovering::getUrl())->assertForbidden();
        }

        foreach (['privacy.manage', 'pages.manage'] as $missing) {
            $this->app->instance(AuthorizationServiceInterface::class, tap(Mockery::mock(AuthorizationServiceInterface::class), static function ($mock) use ($missing): void {
                $mock->shouldReceive('can')->andReturnUsing(static fn (UserModel $user, string $permission): bool => $permission !== $missing);
            }));
            $this->assertFalse(LegalDatumCovering::canAccess());
        }
    }

    public function test_it_looks_only_when_asked_and_marks_nothing(): void
    {
        $this->version('<p>Hoy '.self::DATUM.'</p>');
        $this->version('<p>Escriba a '.self::DATUM.' o <a href="mailto:'.self::DATUM.'">aquí</a></p>');

        Livewire::test(LegalDatumCovering::class)
            ->set('data.datum', self::DATUM)
            ->assertSet('found', null)
            ->call('search')
            ->assertSet('marked', [])
            ->assertSeeHtml('Escriba a <mark')
            ->assertSeeHtml('>'.self::DATUM.'</mark> o aquí')
            ->assertSee(__(self::TEXTS.'kinds.link'))
            ->assertSeeHtml('>mailto:'.self::DATUM.'</mark>')
            ->assertSee('Esta frase está en 1 versión')
            ->assertSee(__(self::TEXTS.'latest_help'))
            // The box and the button come with the first mark
            ->assertDontSee(__(self::TEXTS.'confirmation'))
            ->assertDontSee(__(self::TEXTS.'submit'));
    }

    public function test_it_covers_only_what_is_marked_and_says_what_is_left(): void
    {
        $this->version('<p>Hoy '.self::DATUM.'</p>', 'aviso-legal');
        $this->version('<p>Sin datos</p>');
        $one = $this->version('<p>Escriba a '.self::DATUM.'</p><p>Y a mari'.self::DATUM.'</p>');
        $page = $this->searching();

        $page->set('marked', [$this->groupWith($page, 'Escriba')])
            ->assertSee('Vas a tapar 1 sitio en 1 versión.')
            ->assertSee(__(self::TEXTS.'submit'))
            ->call('cover')
            ->assertHasErrors('confirmed');
        $this->assertSame($one->content, $this->text($one));

        $page->set('confirmed', true)
            ->call('cover')
            ->assertHasNoErrors()
            ->assertNotified(Notification::make()
                ->success()
                ->title('Dato tapado en 1 sitio de 1 versión')
                ->body('Queda 1 sitio sin tapar en las versiones antiguas. El dato sigue en el texto de ahora de "Aviso legal". Quítalo en el editor y guarda. Revisa los textos por si el dato está escrito de otra manera.')
                ->persistent())
            // What is left is on the screen, with nothing marked nor confirmed
            ->assertSet('marked', [])
            ->assertSet('confirmed', false)
            ->assertDontSee('Escriba a')
            ->assertSee('Y a mari');

        $this->assertSame('<p>Escriba a [dato retirado]</p><p>Y a mari'.self::DATUM.'</p>', $this->text($one));
    }

    /** A box ticked for a datum is worth nothing for another (A1) */
    public function test_another_datum_forgets_the_list_the_marks_and_the_box(): void
    {
        $this->version('<p>Sin datos</p>');
        $one = $this->version('<p>Presupuesto de '.self::DATUM.'</p>');
        $page = $this->searching();
        $page->set('marked', [$this->groupWith($page, 'Presupuesto')])->set('confirmed', true)
            ->set('data.datum', 'pre')
            ->assertSet('found', null)
            ->assertSet('marked', [])
            ->assertSet('confirmed', false)
            ->call('cover')
            ->assertNotified($this->refusal(LegalRedactionRefusal::Changed));

        $this->assertSame($one->content, $this->text($one));
    }

    /** The same, all in one request */
    public function test_another_datum_sent_with_the_confirmation_is_refused(): void
    {
        $this->version('<p>Sin datos</p>');
        $one = $this->version('<p>Presupuesto de '.self::DATUM.'</p>');
        $page = $this->searching();

        $page->set('marked', [$this->groupWith($page, 'Presupuesto')])->set('confirmed', true)
            ->update(calls: [['method' => 'cover', 'params' => [], 'path' => '']], updates: ['data.datum' => 'pre'])
            ->assertNotified($this->refusal(LegalRedactionRefusal::Changed));

        $this->assertSame($one->content, $this->text($one));
    }

    /** Marks the summary did not count, the box ticked with them or before: the list stays and the box is asked for again */
    public function test_marks_sent_with_the_confirmation_are_kept_and_ask_for_the_box_again(): void
    {
        $this->version('<p>Sin datos</p>');
        $one = $this->version('<p>Presupuesto de '.self::DATUM.'</p><p>Otra '.self::DATUM.'</p>');

        foreach ([[], ['confirmed' => true]] as $also) {
            $page = $this->searching();
            $both = [$this->groupWith($page, 'Presupuesto'), $this->groupWith($page, 'Otra')];

            $page->set('marked', [$both[0]])->set('confirmed', true)
                ->update(calls: [['method' => 'cover', 'params' => [], 'path' => '']], updates: ['marked' => $both, ...$also])
                ->assertHasErrors('confirmed')
                ->assertSee(__(self::TEXTS.'confirmation_again'))
                ->assertSet('marked', $both)
                ->assertSet('confirmed', false)
                ->assertSee('Vas a tapar 2 sitios en 1 versión.');
            $this->assertSame($one->content, $this->text($one));
        }

        $page->set('confirmed', true)->call('cover')->assertHasNoErrors();
        $this->assertSame('<p>Presupuesto de [dato retirado]</p><p>Otra [dato retirado]</p>', $this->text($one));
    }

    public function test_only_true_ticks_the_box(): void
    {
        $this->version('<p>Sin datos</p>');
        $one = $this->version('<p>Uno '.self::DATUM.'</p>');

        foreach (['no', 'false', 'on', 1, ['x'], null] as $value) {
            $page = $this->searching();
            $page->set('marked', [$this->groupWith($page, 'Uno')])->set('confirmed', $value)->call('cover')->assertHasErrors('confirmed');
        }

        $this->assertSame($one->content, $this->text($one));
    }

    public function test_it_says_what_a_link_says_and_what_only_one_of_the_texts_has(): void
    {
        $this->version('<p>Sin datos</p>');
        $this->version('<p>Texto <a href="mailto:'.self::DATUM.'">la secretaría</a></p><!-- '.self::DATUM.' -->')->forceFill(['rendered' => '<p>Texto <a href="mailto:'.self::DATUM.'">la secretaría</a></p><p>Dice '.self::DATUM.'</p>'])->save();

        $page = $this->searching()
            ->assertSee(__(self::TEXTS.'only_in.written'))
            ->assertSee(__(self::TEXTS.'only_in.shown'));

        // Inside the label of the box, so it is part of its name
        $this->assertMatchesRegularExpression('#<label[^>]*for="datum-[^>]*>(?:(?!</label>).)*'.preg_quote(e(__(self::TEXTS.'link_text', ['text' => 'la secretaría'])), '#').'#s', $page->html());
    }

    /** An image in the text itself weighs what it weighs: the page keeps only the bit that is read */
    public function test_a_huge_address_does_not_travel_and_a_list_too_heavy_is_refused(): void
    {
        $this->version('<p>Sin datos</p>');
        $image = str_repeat('QUJD', 200_000);
        $one = $this->version('<p>Uno '.self::DATUM."<img src=\"data:image/png;base64,{$image}/".self::DATUM.'"></p>');
        $page = $this->searching();

        $this->assertLessThan(20_000, strlen((string) json_encode($page->get('found'))));
        $page->set('marked', [$this->groupWith($page, 'Uno')])->set('confirmed', true)->call('cover')->assertHasNoErrors();
        $this->assertStringStartsWith('<p>Uno [dato retirado]<img src="data:', $this->text($one));

        // Few enough places, each with a very long paragraph that has to be shown whole
        $filler = str_repeat('ñandú ', 160);
        $this->version(implode('', array_map(static fn (int $number): string => "<p>{$number} {$filler}Berta {$filler}{$number}</p>", range(1, 299))));
        $this->searching('Berta')->assertSet('found', null)->assertNotified($this->refusal(LegalRedactionRefusal::TooManyPlaces, 'not_searched'));
    }

    /** It travels as text inside a text: each quote weighs four bytes there, not two */
    public function test_the_weight_of_the_list_is_what_the_browser_sends(): void
    {
        foreach ([[150_000, false], [200_000, true]] as [$quotes, $refused]) {
            $group = new LegalDatumGroupDTO('g1', 'aviso-legal', LegalDatumPlaceKind::Text, str_repeat('"', $quotes), 'Ana', '', null, null, null, false, ['v' => ['at' => new DateTimeImmutable, 'places' => ['x']]]);
            $this->app->instance(LegalVersionRedactionInterface::class, tap(Mockery::mock(LegalVersionRedactionInterface::class), static function ($mock) use ($group): void {
                $mock->shouldReceive('search')->andReturn(new LegalDatumSearchDTO([$group]));
            }));

            $this->assertSame($refused, $this->searching()->get('found') === null);
        }
    }

    public function test_other_marks_need_the_box_again(): void
    {
        $this->version('<p>Sin datos</p>');
        $this->version('<p>Uno '.self::DATUM.'</p><p>Dos '.self::DATUM.'</p>');
        $page = $this->searching();

        $page->set('marked', [$this->groupWith($page, 'Uno')])->set('confirmed', true)
            ->set('marked', [$this->groupWith($page, 'Uno'), $this->groupWith($page, 'Dos')])
            ->assertSet('confirmed', false)
            ->assertSee('Vas a tapar 2 sitios en 1 versión.');
    }

    public function test_a_version_that_changed_meanwhile_is_not_touched_and_the_list_goes(): void
    {
        $this->version('<p>Sin datos</p>');
        $one = $this->version('<p>Uno '.self::DATUM.'</p>');
        $two = $this->version('<p>Dos '.self::DATUM.'</p>');
        $page = $this->searching();
        $page->set('marked', [$this->groupWith($page, 'Uno'), $this->groupWith($page, 'Dos')])->set('confirmed', true);
        $two->forceFill(['rendered' => '<p>Dos o tres '.self::DATUM.'</p>'])->save();

        $page->call('cover')->assertNotified($this->refusal(LegalRedactionRefusal::Changed))->assertSet('found', null);

        $this->assertSame($one->content, $this->text($one));
    }

    public function test_a_mark_of_the_latest_version_or_of_nothing_is_no_mark(): void
    {
        $latest = $this->version('<p>Hoy '.self::DATUM.'</p>');
        $page = $this->searching();

        $page->set('marked', [$this->groupWith($page, 'Hoy'), 'forged', ['x']])->set('confirmed', true)
            ->assertDontSee(__(self::TEXTS.'submit'))
            ->call('cover')
            ->assertNotified($this->refusal(LegalRedactionRefusal::NothingMarked));

        $this->assertSame($latest->content, $this->text($latest));
    }

    public function test_the_browser_cannot_write_what_was_found_nor_the_summary(): void
    {
        foreach (['found', 'summarised'] as $property) {
            try {
                Livewire::test(LegalDatumCovering::class)->set($property, []);
                $this->fail('It is locked');
            } catch (CannotUpdateLockedPropertyException $exception) {
                $this->assertSame($property, $exception->property);
            }
        }
    }

    public function test_it_says_when_no_version_says_it_and_when_it_cannot_be_looked_for(): void
    {
        $this->version('<p>Texto</p>');

        $this->searching()->assertSee(__(self::TEXTS.'none'))->assertSee(__(self::TEXTS.'none_help'));
        $this->searching('ab')->assertHasErrors('data.datum')->assertSet('found', null);
        $this->searching('----')->assertNotified($this->refusal(LegalRedactionRefusal::TooShort, 'not_searched'));
    }

    public function test_it_is_done_even_when_what_is_left_cannot_be_counted(): void
    {
        $this->version('<p>Sin datos</p>');
        $one = $this->version('<p>Uno '.self::DATUM.'</p>');
        $real = app(LegalVersionRedactionInterface::class);
        $page = $this->searching();
        $page->set('marked', [$this->groupWith($page, 'Uno')])->set('confirmed', true);
        $this->app->instance(LegalVersionRedactionInterface::class, tap(Mockery::mock(LegalVersionRedactionInterface::class), static function ($mock) use ($real): void {
            $mock->shouldReceive('cover')->andReturnUsing($real->cover(...));
            $mock->shouldReceive('search')->andThrow(LegalRedactionRefusedException::because(LegalRedactionRefusal::Unavailable));
        }));

        $page->call('cover')->assertNotified(Notification::make()->success()->title('Dato tapado en 1 sitio de 1 versión')->body(__(self::TEXTS.'left_unknown').' '.__(self::TEXTS.'look_again'))->persistent());

        $this->assertSame('<p>Uno [dato retirado]</p>', $this->text($one));
    }

    public function test_nothing_is_looked_for_while_impersonating(): void
    {
        $this->version('<p>'.self::DATUM.'</p>');
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $context->shouldReceive('mode')->andReturn(ImpersonationMode::Simulate);
        $this->app->instance(ImpersonationContextInterface::class, $context);

        $this->searching()->assertSet('found', null)->assertNotified($this->refusal(LegalRedactionRefusal::Impersonating, 'not_searched'));
    }

    public function test_it_says_where_the_datum_is_in_an_assembled_policy_and_never_sends_to_an_editor_that_cannot_mend_it(): void
    {
        $settings = $this->app->make(SettingsServiceInterface::class);
        $settings->set('legal_privacy_mode', 'assembled');
        $settings->set('legal_privacy_applied', '<p>Montada '.self::DATUM.'</p>');
        $settings->set('legal_privacy_addendum', '<p>Apartado '.self::DATUM.'</p>');
        $settings->set('legal_privacy_content', '<p>Propio '.self::DATUM.'</p>');
        $this->version('<p>La última '.self::DATUM.'</p>');

        $this->searching()
            ->assertSee(['en la política de privacidad montada que muestra la página', 'en el apartado de la asociación', 'volvería a salir al pasar a "Texto propio"'])
            ->assertSee('La política montada no se edita.')
            ->assertDontSee('Quita el dato en el editor y guarda');
    }
}
