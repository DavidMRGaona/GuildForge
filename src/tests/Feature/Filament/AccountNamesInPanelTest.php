<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\TwoFactor\Services\TwoFactorServiceInterface;
use App\Domain\Authorization\Exceptions\RoleHolderLimitReachedException;
use App\Domain\Events\AssociationRoleLost;
use App\Domain\Impersonation\Enums\ImpersonationMode;
use App\Domain\Proposals\Enums\ProposalStatus;
use App\Domain\Proposals\Enums\ProposalType;
use App\Domain\Proposals\Events\ProposalSubmitted;
use App\Filament\Actions\ResetPublicProfileAction;
use App\Filament\Actions\ResetTwoFactorAction;
use App\Filament\Pages\Settings\PrivacySettings;
use App\Filament\Resources\ArticleResource\Pages\EditArticle;
use App\Filament\Resources\ArticleResource\Pages\ListArticles;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\RelationManagers\ImpersonationsAsImpersonatorRelationManager;
use App\Filament\Resources\UserResource\RelationManagers\RoleAuditRelationManager;
use App\Filament\Widgets\InactiveRolesWidget;
use App\Filament\Widgets\PendingProposalsWidget;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\ImpersonationLogEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\PrivacyRetentionChangeModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleAuditEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\InactiveRolesManagerNotification;
use App\Notifications\ProposalToReviewNotification;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * The panel, its notices and its command call an account by one rule (core#1232): the public name, or
 * the account name when there is none, also when it holds nothing but blanks.
 */
final class AccountNamesInPanelTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string ACCOUNT_NAME = 'Cuenta de Ana';

    private const string BLANK = "\u{00A0} ";

    private UserModel $admin;

    private UserModel $unnamed;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        Filament::setCurrentPanel('admin');
        $this->admin = UserModel::factory()->admin()->create(['display_name' => 'Administración']);
        $this->unnamed = UserModel::factory()->create(['name' => self::ACCOUNT_NAME, 'display_name' => self::BLANK, 'email' => 'ana@example.org']);
        $this->actingAs($this->admin);
    }

    public function test_the_dialogs_of_an_account_name_it(): void
    {
        $twoFactor = $this->app->make(TwoFactorServiceInterface::class);
        $setup = $twoFactor->beginSetup((string) $this->unnamed->id);
        $twoFactor->confirmSetup((string) $this->unnamed->id, (new Google2FA)->getCurrentOtp($setup->secret));

        Livewire::test(ListUsers::class)
            ->mountAction(TestAction::make('impersonate')->table($this->unnamed))
            ->assertMountedActionModalSee(self::ACCOUNT_NAME);
        foreach (['impersonate', ResetTwoFactorAction::NAME, ResetPublicProfileAction::NAME] as $action) {
            Livewire::test(EditUser::class, ['record' => $this->unnamed->getKey()])
                ->mountAction($action)
                ->assertMountedActionModalSee(self::ACCOUNT_NAME);
        }

        // Only a deactivated account is offered to be anonymized
        $this->unnamed->delete();
        Livewire::test(ListUsers::class)
            ->set('tableFilters.trashed.value', '1')
            ->mountAction(TestAction::make('anonymize')->table($this->unnamed))
            ->assertMountedActionModalSee(self::ACCOUNT_NAME);
        Livewire::test(EditUser::class, ['record' => $this->unnamed->getKey()])
            ->mountAction('anonymize')
            ->assertMountedActionModalSee(self::ACCOUNT_NAME);
    }

    public function test_the_histories_name_it(): void
    {
        $viewed = ImpersonationLogEntryModel::query()->create([
            'impersonator_id' => $this->admin->id,
            'target_id' => $this->unnamed->id,
            'mode' => ImpersonationMode::ReadOnly,
            'started_at' => now()->subHour(),
        ]);
        Livewire::test(ImpersonationsAsImpersonatorRelationManager::class, ['ownerRecord' => $this->admin, 'pageClass' => EditUser::class])
            ->assertTableColumnStateSet('target_id', self::ACCOUNT_NAME, $viewed);

        $entry = new RoleAuditEntryModel;
        $entry->forceFill(['user_id' => $this->admin->id, 'role_name' => 'rol', 'event' => 'assigned', 'actor_id' => $this->unnamed->id, 'source' => 'panel', 'created_at' => now()])->save();
        Livewire::test(RoleAuditRelationManager::class, ['ownerRecord' => $this->admin, 'pageClass' => EditUser::class])
            ->assertTableColumnStateSet('actor_id', self::ACCOUNT_NAME, $entry);

        $change = PrivacyRetentionChangeModel::query()->forceCreate(['period' => 'deletion_grace', 'previous_amount' => 14, 'new_amount' => 21, 'actor_id' => $this->unnamed->id, 'created_at' => now()]);
        $nobody = PrivacyRetentionChangeModel::query()->forceCreate(['period' => 'deletion_grace', 'previous_amount' => 21, 'new_amount' => 14, 'actor_id' => null, 'created_at' => now()]);
        Livewire::test(PrivacySettings::class)
            ->assertTableColumnStateSet('actor_name', self::ACCOUNT_NAME, $change)
            ->assertTableColumnStateSet('actor_name', null, $nobody);
    }

    public function test_inactive_roles_name_whoever_holds_them_in_the_widget_and_in_the_notice(): void
    {
        RoleModel::query()->firstOrCreate(['name' => 'socio'], ['display_name' => 'Socio']);
        $role = RoleModel::query()->create(['name' => 'junta', 'display_name' => 'Junta', 'requires_association_member' => true]);
        $this->unnamed->roles()->attach($role->id);

        Livewire::test(InactiveRolesWidget::class)
            ->assertTableColumnStateSet('display_name', self::ACCOUNT_NAME, $this->unnamed);

        Notification::fake();
        event(new AssociationRoleLost((string) $this->unnamed->id, ['junta']));
        Notification::assertSentTo(
            $this->admin,
            InactiveRolesManagerNotification::class,
            fn (InactiveRolesManagerNotification $notice): bool => str_contains((string) $notice->toMail($this->admin)->render(), self::ACCOUNT_NAME),
        );
    }

    public function test_a_full_role_names_its_holder(): void
    {
        $role = RoleModel::query()->create(['name' => 'tesoreria', 'display_name' => 'Tesorería', 'max_holders' => 1]);
        $this->unnamed->roles()->attach($role->id);

        Livewire::test(EditRole::class, ['record' => $role->getKey()])
            ->assertSee(__('filament.roles.fields.maxHoldersCurrent', ['name' => self::ACCOUNT_NAME]));

        $this->expectException(RoleHolderLimitReachedException::class);
        $this->expectExceptionMessage(self::ACCOUNT_NAME);
        $this->app->make(AuthorizationServiceInterface::class)->assignRole(UserModel::factory()->create(), 'tesoreria');
    }

    /** An account that exists never reads as a deleted one, with no name at all either */
    public function test_a_proposal_names_whoever_proposed_it_and_only_a_missing_account_is_deleted(): void
    {
        $blank = ArticleModel::factory()->proposal(ProposalStatus::PendingReview, $this->unnamed)->create(['title' => 'Primera']);
        $nameless = UserModel::factory()->create(['name' => 'Cuenta de Berta', 'display_name' => null]);
        $null = ArticleModel::factory()->proposal(ProposalStatus::PendingReview, $nameless)->create(['title' => 'Segunda']);
        $orphan = ArticleModel::factory()->proposal(ProposalStatus::PendingReview)->create(['title' => 'Tercera']);
        ArticleModel::query()->whereKey($orphan->id)->toBase()->update(['proposed_by' => null]);

        Livewire::test(ListArticles::class)
            ->assertTableColumnStateSet('proposer.display_name', self::ACCOUNT_NAME, $blank)
            ->assertTableColumnStateSet('proposer.display_name', 'Cuenta de Berta', $null)
            ->assertTableColumnStateSet('proposer.display_name', null, $orphan->refresh());

        Livewire::test(PendingProposalsWidget::class)
            ->assertSee(self::ACCOUNT_NAME)
            ->assertSee('Cuenta de Berta')
            ->assertSee(__('filament.proposals.section.no_account'));

        Livewire::test(EditArticle::class, ['record' => $null->getKey()])
            ->assertSee('Cuenta de Berta')
            ->assertDontSee(__('filament.proposals.section.no_account'));
        Livewire::test(EditArticle::class, ['record' => $orphan->getKey()])
            ->assertSee(__('filament.proposals.section.no_account'));
    }

    public function test_the_notice_of_a_proposal_names_its_author(): void
    {
        $article = ArticleModel::factory()->proposal(ProposalStatus::PendingReview, $this->unnamed)->create();
        Notification::fake();

        event(new ProposalSubmitted(ProposalType::Article, (string) $article->id, (string) $this->unnamed->id));

        Notification::assertSentTo(
            $this->admin,
            ProposalToReviewNotification::class,
            fn (ProposalToReviewNotification $notice): bool => str_contains((string) $notice->toMail($this->admin)->render(), self::ACCOUNT_NAME),
        );
    }

    public function test_the_command_that_resets_two_factor_names_it(): void
    {
        $this->artisanCommand('users:reset-two-factor', ['email' => 'ana@example.org'])
            ->expectsConfirmation((string) __('two_factor.command.confirm', [
                'email' => 'ana@example.org',
                'name' => self::ACCOUNT_NAME,
                'id' => (string) $this->unnamed->id,
            ]), 'no');
    }
}
