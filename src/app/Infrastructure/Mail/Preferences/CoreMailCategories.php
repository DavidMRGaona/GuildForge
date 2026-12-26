<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Authorization\Services\RoleGrantPolicy;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Messaging\Services\ConversationReaderInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Application\Proposals\Services\ProposalEligibilityServiceInterface;
use App\Application\SystemErrors\Services\SystemErrorsInterface;
use App\Domain\Messaging\Enums\MessagingOpenTo;
use App\Domain\Proposals\Enums\ProposalType;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\AccountDeletion\AccountDeletionsNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The core's own mail categories.
 */
final class CoreMailCategories
{
    /**
     * Verification, password reset, email change, welcome, inactive roles and the warning to an account
     * nobody uses (core#1060): always sent.
     * Only the inactive roles notice also goes to the bell (core#583).
     */
    public const string ACCOUNT = 'core.account';

    /**
     * Changes to the person's two-factor authentication (core#768): turned on or off, a recovery
     * code used, new recovery codes; and the account on its way out (core#1057). Always sent, by mail only.
     */
    public const string ACCOUNT_SECURITY = 'core.account-security';

    /**
     * Decisions about the person, with the reason (core#1317): a private message hidden, private messages
     * withdrawn or given back, their account deactivated. Always sent.
     */
    public const string DECISIONS = 'core.decisions';

    /** Inactive roles of someone the person can grant roles to. */
    public const string ROLE_MANAGEMENT = 'core.role-management';

    /** Proposals from the web waiting for review, to whoever holds the type's review permission (core#577). */
    public const string PROPOSALS_REVIEW = 'core.proposals-review';

    /** What happened to the person's own proposals: approved, returned or rejected (core#577). */
    public const string PROPOSALS_STATUS = 'core.proposals-status';

    /** The first publication of an event, an article or a gallery, in the bell only (core#613). */
    public const string SITE_NEWS = 'core.site-news';

    /** A changed date, time or place of an event the person goes to (core#1027). */
    public const string EVENT_CHANGES = 'core.event-changes';

    /** New private messages in a free conversation, one notice until it is read (core#904). */
    public const string MESSAGES = 'core.messages';

    /** Reported private messages, to whoever holds `messages.moderate` (core#906). */
    public const string MESSAGE_REPORTS = 'core.message-reports';

    public const string SYSTEM_ERRORS = 'core.system-errors';

    /** Accounts on their way out that need the administration, never whose (core#1057). */
    public const string ACCOUNT_DELETIONS = 'core.account-deletions';

    private static function mayHaveProposals(object $user): bool
    {
        if (! $user instanceof UserModel) {
            return false;
        }

        $id = (string) $user->getKey();
        $eligibility = app(ProposalEligibilityServiceInterface::class);

        return array_any(ProposalType::cases(), static fn (ProposalType $type): bool => $eligibility->check($type, $id)->allowed)
            || EventModel::query()->includingUnsubmittedProposals()->where('proposed_by', $id)->exists()
            || ArticleModel::query()->includingUnsubmittedProposals()->where('proposed_by', $id)->exists();
    }

    public static function register(MailCategoryRegistryInterface $registry): void
    {
        $registry->registerMany([
            MailCategoryDTO::mandatory(
                key: self::ACCOUNT,
                section: 'mail.preferences.sections.account',
                label: 'mail.preferences.categories.account.label',
                description: 'mail.preferences.categories.account.description',
                reason: 'mail.preferences.categories.account.reason',
                icon: 'circle-user-round',
                site: true,
            ),
            MailCategoryDTO::mandatory(
                key: self::ACCOUNT_SECURITY,
                section: 'mail.preferences.sections.account',
                label: 'mail.preferences.categories.account_security.label',
                description: 'mail.preferences.categories.account_security.description',
                reason: 'mail.preferences.categories.account_security.reason',
                icon: 'shield-check',
            ),
            MailCategoryDTO::mandatory(
                key: self::DECISIONS,
                section: 'mail.preferences.sections.account',
                label: 'mail.preferences.categories.decisions.label',
                description: 'mail.preferences.categories.decisions.description',
                reason: 'mail.preferences.categories.decisions.reason',
                icon: 'ban',
                site: true,
            ),
            MailCategoryDTO::optional(
                key: self::ROLE_MANAGEMENT,
                section: 'mail.preferences.sections.site_management',
                label: 'mail.preferences.categories.role_management.label',
                description: 'mail.preferences.categories.role_management.description',
                // The same permission that picks who gets InactiveRolesManagerNotification
                audience: static fn (object $user): bool => app(AuthorizationServiceInterface::class)
                    ->can($user, RoleGrantPolicy::ASSIGN_ROLES_PERMISSION),
                icon: 'shield-check',
                // Notices about other people, which come in bursts when the association role changes
                digestible: true,
                site: true,
            ),
            MailCategoryDTO::optional(
                key: self::PROPOSALS_REVIEW,
                section: 'mail.preferences.sections.proposals',
                label: 'mail.preferences.categories.proposals_review.label',
                description: 'mail.preferences.categories.proposals_review.description',
                // The same permissions that pick who gets ProposalToReviewNotification
                audience: static fn (object $user): bool => array_any(
                    ProposalType::cases(),
                    static fn (ProposalType $type): bool => app(AuthorizationServiceInterface::class)
                        ->can($user, $type->reviewPermission()),
                ),
                icon: 'clipboard-check',
                // Proposals arrive in bursts
                digestible: true,
                site: true,
                // Someone is waiting for the review (core#804)
                pushSuggested: true,
            ),
            MailCategoryDTO::optional(
                key: self::PROPOSALS_STATUS,
                section: 'mail.preferences.sections.proposals',
                label: 'mail.preferences.categories.proposals_status.label',
                description: 'mail.preferences.categories.proposals_status.description',
                // Whoever may propose now, or still has proposals (access may have been lost since)
                audience: static fn (object $user): bool => self::mayHaveProposals($user),
                icon: 'clipboard-check',
                site: true,
                pushSuggested: true,
            ),
            MailCategoryDTO::optional(
                key: self::SITE_NEWS,
                section: 'mail.preferences.sections.news',
                label: 'mail.preferences.categories.site_news.label',
                description: 'mail.preferences.categories.site_news.description',
                icon: 'newspaper',
                // Every account, grouped in the bell while unread; never mailed
                site: true,
                mail: false,
            ),
            MailCategoryDTO::optional(
                key: self::EVENT_CHANGES,
                section: 'mail.preferences.sections.events',
                label: 'mail.preferences.categories.event_changes.label',
                description: 'mail.preferences.categories.event_changes.description',
                icon: 'calendar-days',
                // A change of plans: worth hearing at once, never in tomorrow's digest
                site: true,
                pushSuggested: true,
            ),
            MailCategoryDTO::optional(
                key: self::MESSAGES,
                section: 'mail.preferences.sections.account',
                label: 'mail.preferences.categories.messages.label',
                description: 'mail.preferences.categories.messages.description',
                // Whoever may write or still reads a conversation, as for the header's envelope
                audience: static fn (object $user): bool => $user instanceof Authenticatable
                    && (app(MessagingSettingsServiceInterface::class)->openTo() !== MessagingOpenTo::Off
                        || app(ConversationReaderInterface::class)->readsAny($user)),
                icon: 'message-circle',
                site: true,
                pushSuggested: true,
            ),
            MailCategoryDTO::optional(
                key: self::MESSAGE_REPORTS,
                section: 'mail.preferences.sections.site_management',
                label: 'mail.preferences.categories.message_reports.label',
                description: 'mail.preferences.categories.message_reports.description',
                // The same permission that picks who gets MessageReportedNotification
                audience: static fn (object $user): bool => app(AuthorizationServiceInterface::class)->can($user, 'messages.moderate'),
                icon: 'flag',
                site: true,
            ),
            MailCategoryDTO::optional(
                key: self::SYSTEM_ERRORS,
                section: 'mail.preferences.sections.site_management',
                label: 'mail.preferences.categories.system_errors.label',
                description: 'mail.preferences.categories.system_errors.description',
                // The same permission that picks who gets the server error notices (core#955)
                audience: static fn (object $user): bool => app(AuthorizationServiceInterface::class)->can($user, SystemErrorsInterface::PERMISSION),
                icon: 'triangle-alert',
                site: true,
            ),
            MailCategoryDTO::optional(
                key: self::ACCOUNT_DELETIONS,
                section: 'mail.preferences.sections.site_management',
                label: 'mail.preferences.categories.account_deletions.label',
                description: 'mail.preferences.categories.account_deletions.description',
                // The same permission that picks who gets AccountDeletionsNotification
                audience: static fn (object $user): bool => app(AuthorizationServiceInterface::class)->can($user, AccountDeletionsNotification::PERMISSION),
                icon: 'triangle-alert',
                site: true,
            ),
        ]);

        // Framework notifications, which cannot implement HasMailCategory
        $registry->assignNotification(VerifyEmail::class, self::ACCOUNT);
        $registry->assignNotification(ResetPassword::class, self::ACCOUNT);
    }
}
