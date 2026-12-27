<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\Services\LegalPageVersionsInterface;
use App\Application\Legal\Services\LegalTemplatesInterface;
use App\Application\Legal\Services\LegalTextRendererInterface;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Application\Legal\Services\SiteLabelsInterface;
use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Domain\Legal\Enums\LegalTemplateRefusal;
use App\Domain\Legal\Enums\LegalTemplateState;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Exceptions\LegalTextChangedMeanwhileException;
use App\Domain\Legal\Exceptions\LegalTextNotReadableException;
use App\Domain\Legal\Text\LegalTextTargets;
use App\Infrastructure\Legal\LabelFailures;
use App\Infrastructure\Legal\Templates\LegalTemplateCatalog;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Services\LegalPageService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The templates of the legal notice, the cookies and the terms (core#1307).
 */
final class LegalTemplateServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PAGE = 'terminos-y-condiciones';

    /**
     * @return array<string, array{string}>
     */
    public static function pages(): array
    {
        return ['legal notice' => ['aviso-legal'], 'cookies' => ['politica-de-cookies'], 'terms' => [self::PAGE]];
    }

    #[DataProvider('pages')]
    public function test_a_template_that_changes_its_words_needs_a_new_version(string $page): void
    {
        $versions = LegalTemplateCatalog::versions($page);

        $this->assertSame(range(1, count($versions)), array_keys($versions));
        $this->assertSame(
            $versions[LegalTemplateCatalog::version($page)],
            LegalTemplateCatalog::fingerprint((string) LegalTemplateCatalog::content($page)),
            'The words of the template changed: add a version with this fingerprint at the end, and never touch the earlier ones, which are what sites have stored.',
        );
    }

    public function test_the_privacy_policy_has_no_template_here(): void
    {
        $this->assertSame(['aviso-legal', 'politica-de-cookies', self::PAGE], $this->templates()->pages());
        $this->assertNull($this->templates()->content('politica-de-privacidad'));
        $this->assertNull($this->templates()->status('politica-de-privacidad'));
    }

    public function test_a_site_with_no_text_is_told_nothing(): void
    {
        $this->assertSame(LegalTemplateState::NoText, $this->state());

        $this->assertSame(0, $this->templates()->notices());
    }

    public function test_a_text_saved_with_nothing_in_it_is_told_apart_and_gives_no_notice(): void
    {
        foreach (['', '<p> </p>'] as $blank) {
            $this->store($blank);

            $this->assertSame(LegalTemplateState::Blank, $this->state());
            $this->assertSame(0, $this->templates()->notices());
        }

        $this->assertNull($this->apply());
        $this->assertSame(['template_applied'], array_column($this->rows(), 'reason'), 'There was no text to keep');
    }

    public function test_the_same_words_with_another_image_or_link_were_changed_by_hand(): void
    {
        $template = (string) $this->templates()->content(self::PAGE);

        foreach (['<p><img src="https://example.org/a.png" alt=""></p>', '<p><a href="https://example.org"></a></p>'] as $added) {
            $this->store($template.$added);
            $this->assertSame(LegalTemplateState::CurrentEdited, $this->state(), $added);

            $this->store($this->olderTerms().$added);
            $this->assertSame(LegalTemplateState::OlderEdited, $this->state(), $added);
        }

        // Another way of writing the same is not a change
        $this->store(str_replace('<h2>', '<h2 class="titulo">', $template));
        $this->assertSame(LegalTemplateState::Current, $this->state());
    }

    #[DataProvider('pages')]
    public function test_no_template_has_links_nor_images_yet(string $page): void
    {
        $this->assertSame(
            [],
            LegalTextTargets::of((string) LegalTemplateCatalog::content($page)),
            'LegalTemplateCatalog::sameTargets() compares every text with the template of now, which is right only while no version has links nor images. Before adding one, keep the targets of each version next to its fingerprint in VERSIONS and compare a text with those of the version whose words it has. Otherwise an earlier template nobody touched is said to be changed by hand.',
        );
    }

    public function test_the_versions_that_sites_already_have_never_change(): void
    {
        $published = [
            'aviso-legal' => [
                1 => '997f44fccca0d4c76d8f571be580c951350dc6ba9fbf02dd01a49a7fb1a79f39',
                2 => 'b49f07d155c0e92f4772398355f02333e774a3e7b4f47ee655ae306ff76a762c',
            ],
            'politica-de-cookies' => [
                1 => '7ace5e1f4244b73597454decc3fa70513fa4582cff87b8366e6634c6935bf9c6',
                2 => '89b2c4ec7f3e4e47eb719091324093fcc61a2f5bc653724d567086b70d2def28',
            ],
            self::PAGE => [
                1 => '4b84d043ca34beee722c28ba6dbf0af59b71017db2f7b2e0f5a93265f6e85c0f',
                2 => '15f7287d3cfce52bb1b7990afe8b5b067122da5187330935c5d4f722a224a57d',
                3 => '132ac5d052394d1df33973391bd080978b6a192f5b133ec81157b79436219800',
                4 => 'bbb4ae286d8b6504a6d588840ee0fe21c2596608e671de422d33c480dec7a392',
            ],
        ];

        // A new version goes here too, once it is published
        foreach ($published as $page => $versions) {
            $this->assertSame($versions, array_slice(LegalTemplateCatalog::versions($page), 0, count($versions), true), $page);
        }
    }

    #[DataProvider('pages')]
    public function test_the_text_of_now_is_recognised_even_as_the_editor_writes_it(string $page): void
    {
        $content = (string) $this->templates()->content($page);
        $this->store(str_replace(["\n", '<li>', '</li>'], ['', '<li><p>', '</p></li>'], $content), $page);

        $this->assertSame(LegalTemplateState::Current, $this->state($page));
    }

    public function test_an_earlier_template_is_recognised_though_nobody_noted_it(): void
    {
        $this->store($this->olderTerms());

        $status = $this->templates()->status(self::PAGE);

        $this->assertSame(LegalTemplateState::Older, $status?->state);
        $this->assertTrue($status->hasNotice());
        $this->assertSame(1, $this->templates()->notices());
    }

    public function test_nothing_is_claimed_of_a_text_that_matches_no_template(): void
    {
        $this->store('<p>Nuestras condiciones</p>');

        $status = $this->templates()->status(self::PAGE);

        $this->assertSame(LegalTemplateState::Unknown, $status?->state);
        $this->assertTrue($status->hasNotice());
    }

    public function test_a_text_edited_from_a_template_is_told_only_of_a_newer_one(): void
    {
        $current = LegalTemplateCatalog::version(self::PAGE);
        $this->store('<p>Nuestras condiciones</p>');

        $this->settings()->set('legal_terms_template_version', (string) $current);
        $this->assertSame(LegalTemplateState::CurrentEdited, $this->state());
        $this->assertSame(0, $this->templates()->notices());

        $this->settings()->set('legal_terms_template_version', (string) ($current - 1));
        $this->assertSame(LegalTemplateState::OlderEdited, $this->state());
        $this->assertSame(1, $this->templates()->notices());

        $this->settings()->set('legal_terms_template_version', 'otra cosa');
        $this->assertSame(LegalTemplateState::Unknown, $this->state());
    }

    public function test_keeping_the_own_text_puts_the_notice_aside_until_the_next_version(): void
    {
        $this->store('<p>Nuestras condiciones</p>');
        $current = LegalTemplateCatalog::version(self::PAGE);

        $this->assertNull($this->templates()->keepOwnText(self::PAGE, $current, $this->seen(), null));

        $status = $this->templates()->status(self::PAGE);
        $this->assertSame(LegalTemplateState::Unknown, $status?->state);
        $this->assertTrue($status->kept);
        $this->assertFalse($status->hasNotice());
        $this->assertSame('<p>Nuestras condiciones</p>', $this->settings()->getStored('legal_terms_content'));
        $this->assertSame(0, LegalPageVersionModel::query()->count());

        // What was put aside was the version before
        $this->settings()->set('legal_terms_template_kept', (string) ($current - 1));
        $this->assertTrue($this->templates()->status(self::PAGE)?->hasNotice());
    }

    public function test_applying_replaces_the_text_and_leaves_the_one_it_replaces_in_the_history(): void
    {
        $actor = (string) UserModel::factory()->admin()->create()->id;
        $this->store('<p>Nuestras condiciones</p>', published: true);
        $this->settings()->set('legal_terms_template_kept', '1');

        $this->assertNull($this->apply($actor));

        $this->assertSame($this->templates()->content(self::PAGE), $this->settings()->getStored('legal_terms_content'));
        $this->assertSame('1', $this->settings()->getStored('legal_terms_published'));
        $this->assertSame(LegalTemplateState::Current, $this->state());
        $this->assertFalse($this->templates()->status(self::PAGE)?->kept);
        $rows = $this->rows();
        $this->assertSame(['before_history', 'template_applied'], array_column($rows, 'reason'));
        $this->assertSame('<p>Nuestras condiciones</p>', $rows[0]['content']);
        $this->assertNull($rows[0]['changed_by']);
        $this->assertSame($actor, $rows[1]['changed_by']);
        $this->assertStringNotContainsString('{{', $rows[1]['rendered']);
    }

    public function test_it_answers_with_the_page_as_it_was_written(): void
    {
        $this->store('<p>Nuestras condiciones</p>', published: true);

        $result = $this->templates()->apply(self::PAGE, LegalTemplateCatalog::version(self::PAGE), $this->seen(), true, null);

        $this->assertNull($result->refusal);
        $this->assertSame($this->seen(), $result->text?->fingerprint());
    }

    public function test_the_search_finds_the_template_once_applied(): void
    {
        $this->store('<p>Nuestras condiciones hablan de zarigüeyas</p>', published: true);
        $body = static fn (): string => (string) DB::table('search_documents')->where('type', 'pages')->where('source_id', self::PAGE)->value('body');
        $this->assertStringContainsString('zarigüeyas', $body());

        $this->assertNull($this->apply());

        $this->assertStringNotContainsString('zarigüeyas', $body());
        $this->assertStringContainsString('Moderación, avisos y reclamaciones', $body());
    }

    public function test_after_a_refusal_the_cached_settings_say_what_is_stored(): void
    {
        $this->store('<p>Nuestras condiciones</p>');
        $this->assertSame(1, $this->templates()->notices());
        LegalPageVersionModel::creating(static fn () => throw new RuntimeException('no space left'));

        try {
            $this->apply();
            $this->fail('It was applied without its version');
        } catch (LegalHistoryNotWritableException) {
            // The text had been written already when it failed
        } finally {
            LegalPageVersionModel::flushEventListeners();
        }

        $this->assertSame('<p>Nuestras condiciones</p>', $this->settings()->get('legal_terms_content'));
        $this->assertSame(1, $this->templates()->notices());
        $this->app->forgetScopedInstances();
        $this->assertSame('<p>Nuestras condiciones</p>', $this->settings()->get('legal_terms_content'), 'Nor in the next request');
    }

    public function test_applying_never_publishes_a_page(): void
    {
        $this->store('<p>Nuestras condiciones</p>');

        $this->assertNull($this->apply());

        $this->assertFalse($this->texts()[self::PAGE]->published);
        $this->assertFalse((bool) $this->rows()[1]['published']);
    }

    public function test_the_text_as_it_was_written_is_kept_though_the_history_only_had_the_same_page_with_other_labels(): void
    {
        $this->settings()->set('legal_entity_name', 'Dados');
        $this->store('<p>Somos Dados</p>', published: true);
        $this->app->make(LegalPageVersionsInterface::class)->reviewCurrent(self::PAGE);
        // The page shows the same, so no version was made of this one
        $this->store('<p>Somos {{nombre}}</p>', published: true);

        $this->assertNull($this->apply());

        $this->assertContains('<p>Somos {{nombre}}</p>', array_column($this->rows(), 'content'));
    }

    public function test_a_text_whose_labels_cannot_be_read_is_kept_all_the_same(): void
    {
        $this->store('<p>Texto con {{tabla_cookies}}</p>', published: true);
        $this->app->bind(SiteLabelsInterface::class, static fn (): SiteLabelsInterface => new class implements SiteLabelsInterface
        {
            public function resolve(string $html): string
            {
                if (str_contains($html, '{{tabla_cookies}}')) {
                    LabelFailures::note();
                }

                return $html;
            }
        });
        $this->forgetRenderer();

        $this->assertNull($this->apply());

        $this->assertContains('<p>Texto con {{tabla_cookies}}</p>', array_column($this->rows(), 'content'));
    }

    public function test_the_box_and_the_version_seen_are_checked_on_the_server(): void
    {
        $this->store('<p>Nuestras condiciones</p>');
        $current = LegalTemplateCatalog::version(self::PAGE);

        $this->assertSame(LegalTemplateRefusal::NotAccepted, $this->templates()->apply(self::PAGE, $current, $this->seen(), false, null)->refusal);
        $this->assertSame(LegalTemplateRefusal::TemplateChanged, $this->templates()->apply(self::PAGE, $current - 1, $this->seen(), true, null)->refusal);
        $this->assertSame(LegalTemplateRefusal::TemplateChanged, $this->templates()->keepOwnText(self::PAGE, $current - 1, $this->seen(), null));
        $this->assertUntouched();
    }

    public function test_it_never_undoes_what_somebody_saved_meanwhile(): void
    {
        $this->store('<p>Lo que veía</p>');
        $seen = $this->seen();
        $this->store('<p>Nuestras condiciones</p>');
        $current = LegalTemplateCatalog::version(self::PAGE);

        foreach ([
            fn (): ?LegalTemplateRefusal => $this->templates()->apply(self::PAGE, $current, $seen, true, null)->refusal,
            fn (): ?LegalTemplateRefusal => $this->templates()->keepOwnText(self::PAGE, $current, $seen, null),
        ] as $change) {
            try {
                $change();
                $this->fail('A text somebody else saved was not noticed');
            } catch (LegalTextChangedMeanwhileException) {
                $this->assertUntouched();
            }
        }
    }

    public function test_a_change_in_another_page_does_not_stop_it(): void
    {
        $this->store('<p>Nuestras condiciones</p>');
        $seen = $this->seen();
        $this->store('<p>Otro aviso</p>', 'aviso-legal');

        $this->assertNull($this->templates()->apply(self::PAGE, LegalTemplateCatalog::version(self::PAGE), $seen, true, null)->refusal);
        $this->assertSame('<p>Otro aviso</p>', $this->settings()->getStored('legal_notice_content'));
    }

    public function test_it_is_refused_while_impersonating(): void
    {
        $this->store('<p>Nuestras condiciones</p>');
        $seen = $this->seen();
        $context = Mockery::mock(ImpersonationContextInterface::class);
        $context->shouldReceive('isActive')->andReturn(true);
        $this->app->instance(ImpersonationContextInterface::class, $context);
        $current = LegalTemplateCatalog::version(self::PAGE);

        foreach ([
            fn (): ?LegalTemplateRefusal => $this->templates()->apply(self::PAGE, $current, $seen, true, null)->refusal,
            fn (): ?LegalTemplateRefusal => $this->templates()->keepOwnText(self::PAGE, $current, $seen, null),
        ] as $change) {
            try {
                $change();
                $this->fail('It was changed while impersonating');
            } catch (LegalHistoryNotWritableException $exception) {
                $this->assertTrue($exception->isImpersonation());
                $this->assertUntouched();
            }
        }
    }

    public function test_without_its_version_in_the_history_nothing_is_saved(): void
    {
        $this->store('<p>Nuestras condiciones</p>');
        LegalPageVersionModel::creating(static fn () => throw new RuntimeException('no space left'));

        try {
            $this->apply();
            $this->fail('It was applied without its version');
        } catch (LegalHistoryNotWritableException) {
            $this->assertUntouched();
            $this->assertNull($this->settings()->getStored('legal_terms_template_version'));
        } finally {
            LegalPageVersionModel::flushEventListeners();
        }
    }

    public function test_a_template_with_a_datum_that_cannot_be_read_is_not_applied(): void
    {
        $this->store('<p>Nuestras condiciones</p>');
        $this->app->bind(SiteLabelsInterface::class, static fn (): SiteLabelsInterface => new class implements SiteLabelsInterface
        {
            public function resolve(string $html): string
            {
                if (str_contains($html, '{{denunciar_contenido}}')) {
                    LabelFailures::note();
                }

                return $html;
            }
        });
        $this->forgetRenderer();

        try {
            $this->apply();
            $this->fail('A template that cannot be read was applied');
        } catch (LegalTextNotReadableException $exception) {
            $this->assertSame([self::PAGE], $exception->pages);
            $this->assertUntouched();
        }
    }

    public function test_the_log_says_who_and_which_page_and_never_the_text(): void
    {
        $log = Log::spy();
        $this->store('<p>Nuestras condiciones</p>');

        $this->apply('0190aaaa-0000-7000-8000-000000000001');

        $log->shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => $context === [
            'actor_id' => '0190aaaa-0000-7000-8000-000000000001',
            'page' => self::PAGE,
            'version' => LegalTemplateCatalog::version(self::PAGE),
        ])->once();
    }

    public function test_what_is_noted_of_a_saved_text(): void
    {
        $current = LegalTemplateCatalog::version(self::PAGE);
        $template = (string) $this->templates()->content(self::PAGE);
        $noted = function (string $before, string $after, ?int $offered = null, bool $restored = false): ?string {
            $this->templates()->noteSaved(self::PAGE, $before, $after, $offered, $restored);
            $stored = $this->settings()->getStored('legal_terms_template_version');

            return $stored === null ? null : (string) $stored;
        };

        $this->assertSame((string) $current, $noted('', $template, $current), 'The text the editor offered, as it was');
        $this->assertSame((string) $current, $noted($template, $template.'<p>Más</p>'), 'Edited by hand, it still comes from it');
        $this->assertSame((string) $current, $noted($template.'<p>Más</p>', $template.'<p>Más y más</p>'));
        $this->assertSame('2', $noted('<p>Otro</p>', $this->olderTerms()), 'A known text says itself which one it is');
        $this->assertSame('', $noted($template, '<p>De otra época</p>', restored: true), 'Nobody knows where a restored text came from');
        $this->assertSame('2', $noted($template, $this->olderTerms(), restored: true), 'Unless it is known');
        $this->assertSame((string) $current, $noted('', $template.'<p>Más</p>', $current), 'Changed before the first save');
        $this->assertSame('', $noted($template, ''), 'With no text there is nothing to say');
        $this->assertSame('', $noted('', '<p>Escrito desde cero</p>'));
        // Stored before anything was noted: its words said which one it was
        $this->assertSame('2', $noted($this->olderTerms(), '<p>Retocado</p>'));
    }

    private function assertUntouched(): void
    {
        $this->assertSame('<p>Nuestras condiciones</p>', $this->settings()->getStored('legal_terms_content'));
        $this->assertSame([], $this->rows());
        $this->assertTrue($this->templates()->status(self::PAGE)?->hasNotice());
    }

    private function apply(?string $actor = null): ?LegalTemplateRefusal
    {
        return $this->templates()->apply(self::PAGE, LegalTemplateCatalog::version(self::PAGE), $this->seen(), true, $actor)->refusal;
    }

    private function olderTerms(): string
    {
        return (string) file_get_contents(base_path('tests/Fixtures/legal/terms-2026-12-22.html'));
    }

    private function state(string $page = self::PAGE): ?LegalTemplateState
    {
        return $this->templates()->status($page)?->state;
    }

    private function seen(): string
    {
        return $this->texts()[self::PAGE]->fingerprint();
    }

    /**
     * @return array<string, LegalPageSnapshotDTO>
     */
    private function texts(): array
    {
        return $this->app->make(LegalTextStoreInterface::class)->read();
    }

    /**
     * @return list<array<string, mixed>> oldest first
     */
    private function rows(): array
    {
        return array_values(LegalPageVersionModel::query()->where('page', self::PAGE)->orderBy('created_at')->orderBy('id')->get()->map(static fn (LegalPageVersionModel $row): array => $row->getAttributes())->all());
    }

    private function store(string $content, string $page = self::PAGE, bool $published = false): void
    {
        $prefix = LegalPageService::LEGAL_PAGES[$page]['prefix'];
        $this->settings()->set($prefix.'content', $content);
        $this->settings()->set($prefix.'published', $published ? '1' : '');
    }

    private function forgetRenderer(): void
    {
        $this->app->forgetInstance(LegalPageServiceInterface::class);
        $this->app->forgetInstance(LegalTextRendererInterface::class);
    }

    private function settings(): SettingsServiceInterface
    {
        return $this->app->make(SettingsServiceInterface::class);
    }

    private function templates(): LegalTemplatesInterface
    {
        return $this->app->make(LegalTemplatesInterface::class);
    }
}
