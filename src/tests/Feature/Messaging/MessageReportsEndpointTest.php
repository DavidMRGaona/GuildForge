<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging;

use App\Application\Impersonation\Services\ImpersonationServiceInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingReportModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * `POST /mensajes/entradas/{entry}/denuncias` (core#906).
 */
final class MessageReportsEndpointTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
    }

    public function test_a_reader_reports_somebody_elses_message(): void
    {
        [$ana, $luis, $entry] = $this->conversation();

        $this->actingAs($luis)
            ->postJson($this->url($entry), ['reason' => 'spam', 'note' => 'Vende cosas'])
            ->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['reported' => true]);

        $report = MessagingReportModel::query()->sole();
        $this->assertSame((string) $ana->id, $report->message_author_id);
        $this->assertSame('Vende cosas', $report->note);
    }

    public function test_the_reason_must_be_one_of_the_list_and_the_note_short(): void
    {
        [, $luis, $entry] = $this->conversation();
        $this->actingAs($luis);

        $this->postJson($this->url($entry), [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($this->url($entry), ['reason' => 'boring'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($this->url($entry), ['reason' => 'other', 'note' => str_repeat('a', MessagingRules::REPORT_NOTE_MAX_LENGTH + 1)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('note');
        $this->assertSame(0, MessagingReportModel::query()->count());
    }

    public function test_reporting_twice_or_ones_own_message_is_refused_under_the_reason(): void
    {
        [$ana, $luis, $entry] = $this->conversation();

        $this->actingAs($ana)->postJson($this->url($entry), ['reason' => 'spam'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => __('messaging.refusals.not_reportable')]);

        $this->actingAs($luis)->postJson($this->url($entry), ['reason' => 'spam'])->assertCreated();
        $this->actingAs($luis)->postJson($this->url($entry), ['reason' => 'spam'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason' => __('messaging.refusals.already_reported')]);
    }

    public function test_an_outsider_gets_the_same_404_as_a_message_that_does_not_exist(): void
    {
        [, , $entry] = $this->conversation();
        $eva = $this->person('Eva');

        $outsider = $this->actingAs($eva)->postJson($this->url($entry), ['reason' => 'spam'])->assertNotFound();
        $unknown = $this->actingAs($eva)->postJson($this->url('0193b3a4-0000-7000-8000-000000000000'), ['reason' => 'spam'])->assertNotFound();

        $this->assertSame($unknown->json('message'), $outsider->json('message'));
        $this->assertSame(0, MessagingReportModel::query()->count());
    }

    public function test_guests_and_impersonators_report_nothing(): void
    {
        [, $luis, $entry] = $this->conversation();

        $this->postJson($this->url($entry), ['reason' => 'spam'])->assertUnauthorized();

        $admin = UserModel::factory()->admin()->create(['display_name' => 'Admin']);
        $this->actingAs($admin);
        $this->app->make(ImpersonationServiceInterface::class)->start($admin, $luis, ImpersonationMode::Simulate);
        $this->postJson($this->url($entry), ['reason' => 'spam'])->assertForbidden()->assertJson(['error' => 'impersonating']);

        $this->assertSame(0, MessagingReportModel::query()->count());
    }

    public function test_reports_are_also_limited_per_hour(): void
    {
        $limits = RateLimiter::limiter('messages-reports');
        $this->assertNotNull($limits);
        [, $luis] = $this->conversation();
        $request = Request::create('/');
        $request->setUserResolver(static fn (): UserModel => $luis);

        $this->assertSame([60, 3600], array_map(static fn (Limit $limit): int => $limit->decaySeconds, $limits($request)));
    }

    public function test_reports_have_their_own_limit_per_account(): void
    {
        [$ana, $luis] = $this->conversation();
        $this->actingAs($luis);
        $id = ConversationId::fromString((string) MessagingEntryModel::query()->value('conversation_id'));
        $messages = app(PrivateMessagesInterface::class);

        for ($i = 0; $i < MessagingRules::REPORTS_PER_MINUTE; $i++) {
            $entry = $messages->post($ana, $id, "Mensaje {$i}");
            $this->postJson($this->url($entry->id), ['reason' => 'spam'])->assertCreated();
        }
        $entry = $messages->post($ana, $id, 'Uno más');
        $this->postJson($this->url($entry->id), ['reason' => 'spam'])->assertTooManyRequests();
    }

    /**
     * @return array{UserModel, UserModel, string}
     */
    private function conversation(): array
    {
        $ana = $this->person('Ana');
        $luis = $this->person('Luis');
        $id = app(PrivateMessagesInterface::class)->start($ana, null, [(string) UserProfileModel::query()->whereKey($luis->id)->value('handle')], 'Hola');

        return [$ana, $luis, (string) MessagingEntryModel::query()->where('conversation_id', $id->value)->value('id')];
    }

    private function url(string $entry): string
    {
        return '/mensajes/entradas/'.$entry.'/denuncias';
    }

    private function person(string $name): UserModel
    {
        $user = UserModel::factory()->create(['display_name' => $name, 'email_verified_at' => now()]);
        UserProfileModel::query()->whereKey($user->id)->update(['visibility' => 'public']);

        return $user;
    }
}
