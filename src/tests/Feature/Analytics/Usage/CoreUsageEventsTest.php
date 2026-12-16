<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics\Usage;

use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Proposals\DTOs\ProposalSettingsDTO;
use App\Application\Proposals\DTOs\ProposalTypeSettingsDTO;
use App\Application\Proposals\Services\ProposalSettingsServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Proposals\Enums\ProposalStatus;
use App\Infrastructure\Analytics\Usage\CoreUsageEvents;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\SiteNotificationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Mail\ContactFormMail;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\Analytics\InteractsWithUsageEvents;
use Tests\Support\Knowledge\CreatesKnowledgeRecords;
use Tests\Support\SiteNotifications\SiteTestNotification;
use Tests\Support\WebPush\EnablesWebPush;
use Tests\TestCase;

/**
 * The core's own usage events (core#945): each is recorded once, when the action is done, with
 * nothing personal, and nothing when it fails or is undone.
 */
final class CoreUsageEventsTest extends TestCase
{
    use CreatesKnowledgeRecords;
    use EnablesWebPush;
    use InteractsWithUsageEvents;
    use LazilyRefreshDatabase;

    public function test_every_declaration_of_the_core_is_valid_and_the_list_is_the_agreed_one(): void
    {
        $names = array_map(static fn ($definition): string => $definition->name, CoreUsageEvents::definitions());

        foreach (['core.account.registered', 'core.auth.signed_in', 'core.profile.updated', 'core.proposal.submitted', 'core.push.subscribed', 'core.notice.opened', 'core.conversation.started', 'core.contact.sent', 'core.knowledge.guide_viewed', 'core.calendar.added'] as $name) {
            $this->assertContains($name, $names);
            $this->assertInstanceOf(UsageEventDefinitionDTO::class, app(UsageEventCatalogInterface::class)->find($name));
        }
    }

    public function test_registering_records_an_account_once_and_a_refused_registration_nothing(): void
    {
        $usage = $this->fakeUsageEvents();

        $this->post('/registro', ['name' => '', 'email' => 'no-es-un-correo'])->assertSessionHasErrors();
        $usage->assertNothingRecorded();

        $this->post('/registro', [
            'name' => 'Ana Prueba',
            'display_name' => 'Ana Prueba',
            'email' => 'ana@example.com',
            'password' => 'correct horse battery staple',
            'password_confirmation' => 'correct horse battery staple',
        ])->assertRedirect();

        $usage->assertRecorded('core.account.registered', []);
        // Signing up is not signing in: the account is logged in by the registration itself
        $usage->assertNotRecorded('core.auth.signed_in');
    }

    public function test_the_password_sign_in_counts_once_and_a_refused_one_nothing(): void
    {
        $usage = $this->fakeUsageEvents();
        $user = UserModel::factory()->create(['email' => 'user@example.com']);

        $this->post('/iniciar-sesion', ['email' => 'user@example.com', 'password' => 'mal'])->assertSessionHasErrors();
        $usage->assertNothingRecorded();

        $this->post('/iniciar-sesion', ['email' => $user->email, 'password' => 'password'])->assertRedirect();

        $usage->assertRecorded('core.auth.signed_in', ['method' => 'password']);
    }

    public function test_sending_a_proposal_to_review_counts_once_with_its_type(): void
    {
        $usage = $this->fakeUsageEvents();
        $this->configureProposals();
        $user = UserModel::factory()->create();
        $article = ArticleModel::factory()->proposal(ProposalStatus::Draft, $user)->create();
        $event = EventModel::factory()->proposal(ProposalStatus::Draft, $user, true)->create();

        $this->actingAs($user)->post("/propuestas/articulos/{$article->id}/enviar")->assertSessionHas('success');
        $usage->assertRecorded('core.proposal.submitted', ['content_type' => 'articles']);
        $usage->assertNotRecorded('core.account.registered');

        $this->actingAs($user)->post("/propuestas/eventos/{$event->id}/enviar")->assertSessionHas('success');
        $usage->assertRecorded('core.proposal.submitted', ['content_type' => 'events']);
    }

    public function test_a_proposal_that_is_not_sent_counts_nothing(): void
    {
        $usage = $this->fakeUsageEvents();
        $this->configureProposals();
        $author = UserModel::factory()->create();
        $intruder = UserModel::factory()->create();
        $article = ArticleModel::factory()->proposal(ProposalStatus::Draft, $author)->create();

        $this->actingAs($intruder)->post("/propuestas/articulos/{$article->id}/enviar")->assertNotFound();
        $usage->assertNothingRecorded();

        // The limit of proposals waiting for review is reached: the send is refused and rolled back
        app(ProposalSettingsServiceInterface::class)->save(new ProposalSettingsDTO(
            events: new ProposalTypeSettingsDTO(enabled: true),
            articles: new ProposalTypeSettingsDTO(enabled: true),
            maxPending: 1,
        ));
        ArticleModel::factory()->proposal(ProposalStatus::PendingReview, $author, true)->create();
        $second = ArticleModel::factory()->proposal(ProposalStatus::Draft, $author)->create();
        $this->actingAs($author)->post("/propuestas/articulos/{$second->id}/enviar")->assertSessionHas('error');
        $this->assertSame(ProposalStatus::Draft, ArticleModel::query()->includingUnsubmittedProposals()->findOrFail($second->id)->proposalStatus());
        $usage->assertNothingRecorded();

        // Proposals switched off for the type
        app(ProposalSettingsServiceInterface::class)->save(new ProposalSettingsDTO(
            events: new ProposalTypeSettingsDTO(enabled: false),
            articles: new ProposalTypeSettingsDTO(enabled: false),
        ));
        $this->actingAs($author)->post("/propuestas/articulos/{$article->id}/enviar")->assertForbidden();
        $usage->assertNothingRecorded();
    }

    public function test_subscribing_a_browser_counts_once_and_its_refresh_never(): void
    {
        $usage = $this->fakeUsageEvents();
        $this->enableWebPush();
        $user = UserModel::factory()->create();
        $payload = $this->payload();

        $this->actingAs($user)->postJson('/avisos/push/suscripcion', $payload)->assertCreated();
        $usage->assertRecorded('core.push.subscribed', []);

        $this->actingAs($user)->putJson('/avisos/push/suscripcion', ['endpoint' => $payload['endpoint']])->assertOk();
        $usage->assertRecorded('core.push.subscribed', [], 1);
    }

    public function test_a_refused_subscription_counts_nothing(): void
    {
        $usage = $this->fakeUsageEvents();
        $this->enableWebPush();
        $user = UserModel::factory()->create();

        $this->actingAs($user)->postJson('/avisos/push/suscripcion', $this->payload(['endpoint' => 'https://example.test/collect']))->assertUnprocessable();
        $this->actingAs($user)->putJson('/avisos/push/suscripcion', ['endpoint' => $this->payload()['endpoint']])->assertNotFound();

        $admin = UserModel::factory()->admin()->create();
        $this->actingAs($admin);
        app(ImpersonationServiceInterface::class)->start($admin, $user, ImpersonationMode::Simulate);
        $this->postJson('/avisos/push/suscripcion', $this->payload())->assertForbidden();

        $usage->assertNothingRecorded();
    }

    public function test_opening_a_notice_counts_its_category_only(): void
    {
        $usage = $this->fakeUsageEvents();
        $this->registerNoticeCategory();
        $user = UserModel::factory()->create();
        $user->notify(new SiteTestNotification('example.replies', new SiteNotificationDTO(title: 'Ana te ha escrito', url: '/foro/temas/privado', body: 'Secreto')));
        $notice = SiteNotificationModel::query()->firstOrFail();

        $this->actingAs($user)->get('/avisos/'.$notice->id)->assertRedirect('/foro/temas/privado');

        $usage->assertRecorded('core.notice.opened', ['category' => 'example.replies']);
    }

    public function test_a_notice_that_is_not_opened_counts_nothing(): void
    {
        $usage = $this->fakeUsageEvents();
        $this->registerNoticeCategory();
        $owner = UserModel::factory()->create();
        $owner->notify(new SiteTestNotification('example.replies', new SiteNotificationDTO(title: 'Aviso', url: '/x')));
        $notice = SiteNotificationModel::query()->firstOrFail();

        $this->actingAs(UserModel::factory()->create())->get('/avisos/'.$notice->id)->assertNotFound();
        $this->actingAs($owner)->get('/avisos/'.Str::uuid())->assertNotFound();

        $usage->assertNothingRecorded();
    }

    public function test_sending_the_contact_form_counts_once_without_the_message(): void
    {
        Mail::fake();
        $usage = $this->fakeUsageEvents();
        app(SettingsServiceInterface::class)->set('contact_email', 'info@example.com');

        $this->post(route('contact.store'), ['name' => 'Ana', 'email' => 'ana@example.com', 'message' => 'Quiero apuntarme', 'website' => ''])->assertSessionHas('success');

        Mail::assertSent(ContactFormMail::class);
        $usage->assertRecorded('core.contact.sent', []);
    }

    public function test_a_contact_form_that_sends_nothing_counts_nothing(): void
    {
        Mail::fake();
        $usage = $this->fakeUsageEvents();

        // Honeypot filled: answered as sent, but nothing is
        app(SettingsServiceInterface::class)->set('contact_email', 'info@example.com');
        $this->post(route('contact.store'), ['name' => 'Bot', 'email' => 'bot@example.com', 'message' => 'spam', 'website' => 'http://spam.test'])->assertSessionHas('success');
        // No address configured
        app(SettingsServiceInterface::class)->set('contact_email', '');
        $this->post(route('contact.store'), ['name' => 'Ana', 'email' => 'ana@example.com', 'message' => 'Hola', 'website' => ''])->assertSessionHas('error');
        // Invalid
        $this->post(route('contact.store'), ['name' => '', 'email' => 'x', 'message' => '', 'website' => ''])->assertSessionHasErrors();

        Mail::assertNothingSent();
        $usage->assertNothingRecorded();
    }

    public function test_reading_a_guide_counts_its_public_id_and_a_hidden_one_nothing(): void
    {
        $usage = $this->fakeUsageEvents();
        $this->knowledgeCategory('getting-started');
        $this->knowledgeGuide('core.main');
        $this->knowledgeGuide('core.locked', ['conditions' => ['permissions' => ['any' => ['no.such_permission']]]]);
        $this->actingAs(UserModel::factory()->create());

        $this->get('/ayuda/core.locked')->assertNotFound();
        $this->get('/ayuda/core.desconocida')->assertNotFound();
        $usage->assertNothingRecorded();

        $this->get('/ayuda/core.main')->assertOk();
        $usage->assertRecorded('core.knowledge.guide_viewed', ['guide_id' => 'core.main']);
    }

    public function test_every_guide_id_fits_the_event_including_the_site_s_own(): void
    {
        $definition = app(UsageEventCatalogInterface::class)->find('core.knowledge.guide_viewed');
        $this->assertNotNull($definition);
        $catalog = app(UsageEventCatalogInterface::class);

        $ids = [];
        foreach (glob(base_path('resources/knowledge/*/*/*.md')) ?: [] as $file) {
            if (preg_match('/^id:\s*["\']?([^"\'\s]+)/m', (string) file_get_contents($file), $match) === 1) {
                $ids[] = $match[1];
            }
        }
        $this->assertNotEmpty($ids);

        // The site's own guides use the reserved `site.` prefix: a short slug fits
        $ids[] = 'site.reglas-de-la-casa';

        foreach (array_unique($ids) as $id) {
            $this->assertSame(['guide_id' => $id], $catalog->clean($definition, ['guide_id' => $id]), "The guide id [{$id}] does not fit the event.");
        }
    }

    public function test_a_site_guide_with_an_id_longer_than_the_event_allows_is_counted_without_it(): void
    {
        $usage = $this->fakeUsageEvents();
        $this->knowledgeCategory('getting-started');
        $long = 'site.'.str_repeat('a', 60);
        $this->knowledgeGuide($long);
        $this->actingAs(UserModel::factory()->create());

        $this->get('/ayuda/'.$long)->assertOk();

        $usage->assertRecorded('core.knowledge.guide_viewed', []);
    }

    private function registerNoticeCategory(): void
    {
        app(MailCategoryRegistryInterface::class)->register(
            MailCategoryDTO::optional(key: 'example.replies', section: 'Example', label: 'Replies', description: 'D', site: true),
            'example',
        );
    }

    private function configureProposals(): void
    {
        app(ProposalSettingsServiceInterface::class)->save(new ProposalSettingsDTO(
            events: new ProposalTypeSettingsDTO(enabled: true),
            articles: new ProposalTypeSettingsDTO(enabled: true),
            maxOpenDrafts: 5,
        ));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'endpoint' => self::ENDPOINT,
            'keys' => ['p256dh' => self::BROWSER_P256DH, 'auth' => self::BROWSER_AUTH],
            ...$overrides,
        ];
    }
}
