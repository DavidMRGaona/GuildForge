<?php

declare(strict_types=1);

namespace Tests\Feature\Filament\Pages;

use App\Application\Messaging\Services\MessageModerationInterface;
use App\Application\Messaging\Services\MessageReportsInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Messaging\Enums\ReportReason;
use App\Domain\Messaging\Enums\ReportResolution;
use App\Filament\Pages\MessageReportsPage;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Messaging\Services\MessagingRestrictions;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingReportModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Filament\Actions\Testing\TestAction;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Livewire\Livewire;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\TestCase;

/**
 * «Mensajes denunciados» (core#906): only `messages.moderate`, only the reported copy, never the
 * reports about one's own messages, and every decision behind a required box.
 */
final class MessageReportsPageTest extends TestCase
{
    use CreatesUsersWithPermissions;
    use LazilyRefreshDatabase;

    private UserModel $moderator;

    protected function setUp(): void
    {
        parent::setUp();

        app(MessagingSettingsServiceInterface::class)->save(MessagingOpenTo::PublicNames);
        $this->moderator = $this->editorWithPermissions([MessageModerationInterface::PERMISSION]);
    }

    public function test_it_sits_in_communication_with_its_slot_and_counts_open_reports(): void
    {
        $this->assertSame(PanelNavigationGroup::Communication->getLabel(), MessageReportsPage::getNavigationGroup());
        $this->assertSame(40, MessageReportsPage::getNavigationSort());
        $this->assertStringEndsWith('/admin/mensajes-denunciados', MessageReportsPage::getUrl());

        $this->actingAs($this->moderator);
        $this->assertNull(MessageReportsPage::getNavigationBadge());
        $this->reported();
        $this->assertSame('1', MessageReportsPage::getNavigationBadge());
    }

    public function test_it_needs_the_moderation_permission(): void
    {
        $this->actingAs(UserModel::factory()->editor()->create());
        $this->get(MessageReportsPage::getUrl())->assertForbidden();

        $this->actingAs($this->moderator);
        $this->get(MessageReportsPage::getUrl())->assertOk()->assertSee('Mensajes denunciados');
    }

    public function test_the_list_shows_open_reports_and_never_those_about_the_viewers_own_messages(): void
    {
        $theirs = $this->reported();
        $mine = $this->reported($this->moderator);
        $this->actingAs($this->moderator);

        Livewire::test(MessageReportsPage::class)
            ->assertCanSeeTableRecords([$theirs])
            ->assertCanNotSeeTableRecords([$mine])
            ->assertDontSee('Texto del mensaje');
        $this->assertSame('1', MessageReportsPage::getNavigationBadge());
    }

    public function test_an_author_named_with_no_break_spaces_is_not_shown_with_a_blank_name(): void
    {
        $author = $this->person('Ana');
        $this->reported($author);
        $author->forceFill(['display_name' => "\u{00A0}"])->save();
        $this->actingAs($this->moderator);

        Livewire::test(MessageReportsPage::class)
            ->assertSee(__('filament.message_reports.fields.author_line', ['name' => __('messaging.people.erased')]));
    }

    public function test_a_forged_call_on_a_report_about_ones_own_message_changes_nothing(): void
    {
        $mine = $this->reported($this->moderator);
        $this->actingAs($this->moderator);

        try {
            Livewire::test(MessageReportsPage::class)
                ->callAction(TestAction::make('dismissReport')->table($mine), ['confirmation' => true]);
        } catch (\Throwable) {
            // Not found among the rows is as good as refused
        }

        $this->assertNull($mine->refresh()->resolution);
    }

    public function test_the_copy_shows_the_reported_message_and_its_surroundings(): void
    {
        $report = $this->reported();
        $this->actingAs($this->moderator);

        $page = Livewire::test(MessageReportsPage::class)->mountAction(TestAction::make('viewCopy')->table($report));
        $instance = $page->instance();
        $this->assertInstanceOf(MessageReportsPage::class, $instance);
        $action = $instance->getMountedAction();
        $this->assertNotNull($action);
        $content = $action->getModalContent();
        $html = match (true) {
            $content instanceof Htmlable => $content->toHtml(),
            $content instanceof View => $content->render(),
            default => (string) $content,
        };

        $this->assertStringContainsString('Texto del mensaje', $html);
        $this->assertStringContainsString('Ana', $html);
        $this->assertStringContainsString('Publicidad o spam', $html);
    }

    public function test_hiding_needs_a_reason_and_the_box(): void
    {
        $report = $this->reported();
        $this->actingAs($this->moderator);

        Livewire::test(MessageReportsPage::class)
            ->callAction(TestAction::make('hideMessage')->table($report), ['reason' => '', 'confirmation' => false])
            ->assertHasFormErrors(['reason', 'confirmation']);
        $this->assertNull($report->refresh()->resolution);

        Livewire::test(MessageReportsPage::class)
            ->callAction(TestAction::make('hideMessage')->table($report), ['reason' => 'Publicidad', 'confirmation' => true])
            ->assertHasNoFormErrors();

        $this->assertSame(ReportResolution::Hidden, $report->refresh()->resolution);
        $this->assertSame('Publicidad', MessagingEntryModel::query()->findOrFail($report->message_id)->hidden_reason);
    }

    public function test_dismissing_needs_the_box(): void
    {
        $report = $this->reported();
        $this->actingAs($this->moderator);

        Livewire::test(MessageReportsPage::class)
            ->callAction(TestAction::make('dismissReport')->table($report), ['confirmation' => false])
            ->assertHasFormErrors(['confirmation']);
        Livewire::test(MessageReportsPage::class)
            ->callAction(TestAction::make('dismissReport')->table($report), ['confirmation' => true])
            ->assertHasNoFormErrors();

        $this->assertSame(ReportResolution::NoAction, $report->refresh()->resolution);
    }

    public function test_messages_are_withdrawn_for_one_to_ninety_days(): void
    {
        $report = $this->reported();
        $this->actingAs($this->moderator);

        Livewire::test(MessageReportsPage::class)
            ->callAction(TestAction::make('restrictAuthor')->table($report), ['days' => 91, 'reason' => 'Acoso', 'confirmation' => true])
            ->assertHasFormErrors(['days']);
        $this->assertFalse(app(MessagingRestrictions::class)->isRestricted((string) $report->message_author_id));

        Livewire::test(MessageReportsPage::class)
            ->callAction(TestAction::make('restrictAuthor')->table($report), ['days' => 7, 'reason' => 'Acoso', 'confirmation' => true])
            ->assertHasNoFormErrors();
        $this->assertTrue(app(MessagingRestrictions::class)->isRestricted((string) $report->message_author_id));
    }

    public function test_a_withdrawal_needs_a_reason_the_author_will_read(): void
    {
        $report = $this->reported();
        $this->actingAs($this->moderator);

        foreach (['', "\u{200B}"] as $blank) {
            Livewire::test(MessageReportsPage::class)
                ->callAction(TestAction::make('restrictAuthor')->table($report), ['days' => 7, 'reason' => $blank, 'confirmation' => true])
                ->assertHasFormErrors(['reason']);
        }

        $this->assertFalse(app(MessagingRestrictions::class)->isRestricted((string) $report->message_author_id));
    }

    public function test_private_messages_are_given_back_only_while_they_are_withdrawn_and_with_the_box(): void
    {
        $report = $this->reported();
        $this->actingAs($this->moderator);
        $offered = function () use ($report): bool {
            $page = Livewire::test(MessageReportsPage::class)->instance();
            $this->assertInstanceOf(MessageReportsPage::class, $page);
            $action = $page->getTable()->getAction('giveBackToAuthor');
            $this->assertNotNull($action);

            return ! $action->record($report)->isHidden();
        };
        $this->assertFalse($offered());
        app(MessageModerationInterface::class)->restrict((string) $this->moderator->id, $report->id, 7, 'Has enviado spam.');
        $this->assertTrue($offered());

        Livewire::test(MessageReportsPage::class)
            ->callAction(TestAction::make('giveBackToAuthor')->table($report), ['confirmation' => false])
            ->assertHasFormErrors(['confirmation']);
        $this->assertTrue(app(MessagingRestrictions::class)->isRestricted((string) $report->message_author_id));

        Livewire::test(MessageReportsPage::class)
            ->callAction(TestAction::make('giveBackToAuthor')->table($report), ['confirmation' => true])
            ->assertHasNoFormErrors()
            ->assertNotified(__('filament.message_reports.actions.given_back'));
        $this->assertFalse(app(MessagingRestrictions::class)->isRestricted((string) $report->message_author_id));
        $this->assertFalse($offered());
    }

    private function reported(?UserModel $author = null): MessagingReportModel
    {
        $author ??= $this->person('Ana');
        if (trim((string) $author->display_name) === '') {
            $author->forceFill(['display_name' => 'Moderadora'])->save();
        }
        $reader = $this->person('Luis');
        UserProfileModel::query()->whereKey($author->id)->update(['visibility' => 'public']);
        $id = app(PrivateMessagesInterface::class)->start($author, null, [(string) UserProfileModel::query()->whereKey($reader->id)->value('handle')], 'Texto del mensaje');
        $entry = (string) MessagingEntryModel::query()->where('conversation_id', $id->value)->value('id');
        app(MessageReportsInterface::class)->report($reader, $entry, ReportReason::Spam, null);

        return MessagingReportModel::query()->where('message_id', $entry)->sole();
    }

    private function person(string $name): UserModel
    {
        $user = UserModel::factory()->create(['display_name' => $name, 'email_verified_at' => now()]);
        UserProfileModel::query()->whereKey($user->id)->update(['visibility' => 'public']);

        return $user;
    }
}
