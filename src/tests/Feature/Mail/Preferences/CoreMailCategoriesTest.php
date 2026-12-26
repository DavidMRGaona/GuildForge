<?php

declare(strict_types=1);

namespace Tests\Feature\Mail\Preferences;

use App\Application\Mail\DTOs\MailPreferenceDTO;
use App\Application\Mail\DTOs\MailPreferenceSectionDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Domain\AccountDeletion\Enums\AccountDeletionReason;
use App\Domain\SiteNews\SiteNewsKind;
use App\Infrastructure\Mail\Preferences\CoreMailCategories;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\AccountDeletion\AccountDeletionRequestedNotification;
use App\Notifications\AccountDeletion\AccountInactivityNotification;
use App\Notifications\AccountDeletion\DeletionsFailedNotification;
use App\Notifications\AccountDeletion\InactiveAccountsNotification;
use App\Notifications\InactiveRolesManagerNotification;
use App\Notifications\InactiveRolesNotification;
use App\Notifications\Moderation\AccountDeactivatedNotification;
use App\Notifications\Moderation\PrivateMessageHiddenNotification;
use App\Notifications\Moderation\PrivateMessagesGivenBackNotification;
use App\Notifications\Moderation\PrivateMessagesWithdrawnNotification;
use App\Notifications\SiteNewsNotification;
use App\Notifications\TwoFactor\RecoveryCodesRegeneratedNotification;
use App\Notifications\TwoFactor\RecoveryCodeUsedNotification;
use App\Notifications\TwoFactor\TwoFactorDisabledNotification;
use App\Notifications\TwoFactor\TwoFactorEnabledNotification;
use App\Notifications\VerifyPendingEmailNotification;
use App\Notifications\WelcomeNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CoreMailCategoriesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_the_account_category_is_mandatory_and_role_management_optional(): void
    {
        $registry = $this->app->make(MailCategoryRegistryInterface::class);

        $this->assertTrue($registry->find(CoreMailCategories::ACCOUNT)?->isMandatory());
        $this->assertFalse($registry->find(CoreMailCategories::ROLE_MANAGEMENT)?->isMandatory());
    }

    public function test_nobody_turns_off_the_decisions_about_them_nor_gets_them_in_the_digest(): void
    {
        $category = $this->app->make(MailCategoryRegistryInterface::class)->find(CoreMailCategories::DECISIONS);

        $this->assertTrue($category?->isMandatory());
        $this->assertTrue($category->mail);
        $this->assertTrue($category->site);
        $this->assertFalse($category->digestible);
    }

    public function test_inactive_role_notices_to_managers_can_wait_for_the_daily_digest(): void
    {
        app()->setLocale('es');
        $registry = $this->app->make(MailCategoryRegistryInterface::class);

        $this->assertTrue($registry->find(CoreMailCategories::ROLE_MANAGEMENT)?->digestible);
        $this->assertFalse($registry->find(CoreMailCategories::ACCOUNT)?->digestible);
        $this->assertSame(
            'Ana tiene roles en pausa: Tesorería',
            (new InactiveRolesManagerNotification('Ana', 'Tesorería', 'id', ['treasury']))->mailDigestLine(new \stdClass)->text,
        );
        // Whom it is about, so erasing them deletes the line (core#1152)
        $this->assertSame('id', (new InactiveRolesManagerNotification('Ana', 'Tesorería', 'id', ['treasury']))->mailDigestLine(new \stdClass)->actorId);
    }

    /**
     * @return iterable<string, array{Notification, string}>
     */
    public static function coreNotifications(): iterable
    {
        yield 'email verification' => [new VerifyEmail, CoreMailCategories::ACCOUNT];
        yield 'password reset' => [new ResetPassword('token'), CoreMailCategories::ACCOUNT];
        yield 'email change' => [new VerifyPendingEmailNotification('new@example.com'), CoreMailCategories::ACCOUNT];
        yield 'welcome' => [new WelcomeNotification('Example site'), CoreMailCategories::ACCOUNT];
        yield 'inactive roles' => [new InactiveRolesNotification('Example site', 'Role'), CoreMailCategories::ACCOUNT];
        yield 'inactive roles to managers' => [new InactiveRolesManagerNotification('Person', 'Role', 'id', ['role']), CoreMailCategories::ROLE_MANAGEMENT];
        yield 'account on its way out' => [new AccountDeletionRequestedNotification('Example site', 'id', AccountDeletionReason::OwnRequest, '2027-01-15T10:00:00+00:00', false), CoreMailCategories::ACCOUNT_SECURITY];
        yield 'account nobody uses' => [new AccountInactivityNotification('Example site', '2027-01-15T10:00:00+00:00', static function (): void {}), CoreMailCategories::ACCOUNT];
        yield 'accounts nobody uses, to the administration' => [new InactiveAccountsNotification(1, '2027-01-15T10:00:00+00:00', [], [], [], 0, [], 0), CoreMailCategories::ACCOUNT_DELETIONS];
        yield 'accounts that could not be erased' => [new DeletionsFailedNotification(1, []), CoreMailCategories::ACCOUNT_DELETIONS];
        yield 'two-factor turned on' => [new TwoFactorEnabledNotification('Example site', '2027-01-15T10:00:00+00:00'), CoreMailCategories::ACCOUNT_SECURITY];
        yield 'two-factor turned off' => [new TwoFactorDisabledNotification('Example site', '2027-01-15T10:00:00+00:00'), CoreMailCategories::ACCOUNT_SECURITY];
        yield 'recovery code used' => [new RecoveryCodeUsedNotification('Example site', '2027-01-15T10:00:00+00:00', 7), CoreMailCategories::ACCOUNT_SECURITY];
        yield 'recovery codes regenerated' => [new RecoveryCodesRegeneratedNotification('Example site', '2027-01-15T10:00:00+00:00'), CoreMailCategories::ACCOUNT_SECURITY];
        yield 'private message hidden' => [new PrivateMessageHiddenNotification('id'), CoreMailCategories::DECISIONS];
        yield 'private messages withdrawn' => [new PrivateMessagesWithdrawnNotification('id'), CoreMailCategories::DECISIONS];
        yield 'private messages given back' => [new PrivateMessagesGivenBackNotification('id'), CoreMailCategories::DECISIONS];
        yield 'account deactivated' => [new AccountDeactivatedNotification('id'), CoreMailCategories::DECISIONS];
        yield 'site news' => [new SiteNewsNotification(SiteNewsKind::Event, '00000000-0000-4000-8000-000000000000'), CoreMailCategories::SITE_NEWS];
    }

    #[DataProvider('coreNotifications')]
    public function test_every_core_mail_has_its_category(Notification $notification, string $category): void
    {
        $this->assertSame(
            $category,
            $this->app->make(MailCategoryRegistryInterface::class)->forNotification($notification)?->key,
        );
    }

    public function test_a_person_sees_the_account_category_locked_with_its_reason(): void
    {
        $sections = $this->app->make(MailPreferenceServiceInterface::class)->sectionsFor(UserModel::factory()->create());

        $this->assertSame([__('mail.preferences.sections.account'), __('mail.preferences.sections.news'), __('mail.preferences.sections.events')], $this->labels($sections));
        $account = $sections[0]->categories[0];
        $this->assertSame(CoreMailCategories::ACCOUNT, $account->key);
        $this->assertTrue($account->mandatory);
        $this->assertTrue($account->enabled);
        $this->assertSame(__('mail.preferences.categories.account.reason'), $account->mandatoryReason);
        $this->assertNotSame('mail.preferences.categories.account.label', $account->label);
    }

    public function test_role_management_shows_to_whoever_can_assign_roles(): void
    {
        $sections = $this->app->make(MailPreferenceServiceInterface::class)->sectionsFor(UserModel::factory()->admin()->create());

        $this->assertSame([
            __('mail.preferences.sections.account'),
            __('mail.preferences.sections.site_management'),
            __('mail.preferences.sections.proposals'),
            __('mail.preferences.sections.news'),
            __('mail.preferences.sections.events'),
        ], $this->labels($sections));
        $this->assertSame(
            [CoreMailCategories::ROLE_MANAGEMENT, CoreMailCategories::MESSAGE_REPORTS, CoreMailCategories::SYSTEM_ERRORS, CoreMailCategories::ACCOUNT_DELETIONS],
            array_map(static fn (MailPreferenceDTO $category): string => $category->key, $sections[1]->categories),
        );
    }

    public function test_server_errors_show_only_to_whoever_sees_them(): void
    {
        $service = $this->app->make(MailPreferenceServiceInterface::class);
        $editor = UserModel::factory()->editor()->create();

        $keys = static fn (array $sections): array => array_merge(...array_map(
            static fn (MailPreferenceSectionDTO $section): array => array_map(static fn (MailPreferenceDTO $category): string => $category->key, $section->categories),
            $sections,
        ));

        $this->assertNotContains(CoreMailCategories::SYSTEM_ERRORS, $keys($service->sectionsFor($editor)));
        $this->assertContains(CoreMailCategories::SYSTEM_ERRORS, $keys($service->sectionsFor(UserModel::factory()->admin()->create())));
    }

    /**
     * @param  list<MailPreferenceSectionDTO>  $sections
     * @return list<string>
     */
    private function labels(array $sections): array
    {
        return array_map(static fn (MailPreferenceSectionDTO $section): string => $section->label, $sections);
    }
}
