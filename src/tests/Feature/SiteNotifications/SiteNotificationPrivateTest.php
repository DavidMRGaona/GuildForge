<?php

declare(strict_types=1);

namespace Tests\Feature\SiteNotifications;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Infrastructure\Persistence\Eloquent\Models\SiteNotificationModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Support\SiteNotifications\SiteTestNotification;
use Tests\TestCase;

/**
 * Private notices (core#904): stored like any other, left out of every list, counter and link while
 * somebody impersonates the person, so not even who writes to whom shows.
 */
final class SiteNotificationPrivateTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(MailCategoryRegistryInterface::class)->register(
            MailCategoryDTO::optional(key: 'example.replies', section: 'Example', label: 'Replies', description: 'D', site: true),
            'example',
        );
    }

    public function test_the_owner_sees_private_notices_like_any_other(): void
    {
        $member = UserModel::factory()->create();
        $this->notify($member, private: false);
        $this->notify($member, private: true);

        $this->actingAs($member)->getJson('/avisos/contador')->assertOk()->assertExactJson(['unread' => 2, 'unseen' => 2]);
        $this->assertSame(1, SiteNotificationModel::query()->where('is_private', true)->count());
    }

    public function test_while_impersonating_private_notices_are_not_there_at_all(): void
    {
        $admin = UserModel::factory()->admin()->create();
        $member = UserModel::factory()->create();
        $this->notify($member, private: false);
        $this->notify($member, private: true);
        $private = SiteNotificationModel::query()->where('is_private', true)->sole();

        foreach ([ImpersonationMode::ReadOnly, ImpersonationMode::Simulate] as $mode) {
            $this->actingAs($admin);
            app(ImpersonationServiceInterface::class)->start($admin, $member, $mode);

            $this->getJson('/avisos/contador')->assertOk()->assertExactJson(['unread' => 1, 'unseen' => 1]);
            $this->getJson('/avisos/recientes')->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.title', 'Pública');
            $this->get('/avisos')->assertOk()->assertInertia(
                static fn (AssertableInertia $page): AssertableInertia => $page->where('siteNotifications.unread', 1),
            );
            $this->get('/avisos/'.$private->id)->assertNotFound();
            $this->post('/impersonar/salir');
        }

        $this->assertNull($private->fresh()?->read_at);
    }

    public function test_a_group_never_mixes_private_and_public_notices(): void
    {
        $member = UserModel::factory()->create();
        $this->notify($member, private: false, groupKey: 'example.topic:1');
        $this->notify($member, private: true, groupKey: 'example.topic:1');

        $this->assertSame(2, SiteNotificationModel::query()->where('user_id', $member->id)->count());
    }

    public function test_marking_a_subject_read_for_one_person_leaves_the_others_unread(): void
    {
        $ana = UserModel::factory()->create();
        $luis = UserModel::factory()->create();
        $this->notify($ana, private: true);
        $this->notify($luis, private: true);

        $changed = app(SiteNotificationServiceInterface::class)->markSubjectReadFor((string) $ana->id, 'example.topic', '1');

        $this->assertSame(1, $changed);
        $this->assertNotNull(SiteNotificationModel::query()->where('user_id', $ana->id)->sole()->read_at);
        $this->assertNull(SiteNotificationModel::query()->where('user_id', $luis->id)->sole()->read_at);
        $this->assertSame(0, app(SiteNotificationServiceInterface::class)->markSubjectReadFor('not-a-uuid', 'example.topic', '1'));
    }

    private function notify(UserModel $user, bool $private, ?string $groupKey = null): void
    {
        $user->notify(new SiteTestNotification(
            'example.replies',
            new SiteNotificationDTO(title: $private ? 'Privada' : 'Pública', url: '/foro/1', groupKey: $groupKey, private: $private),
            new MailSubjectDTO('example.topic', '1', 'Tema'),
        ));
    }
}
