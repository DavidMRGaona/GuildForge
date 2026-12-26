<?php

declare(strict_types=1);

namespace App\Notifications\Moderation;

use App\Application\Services\SiteBrandingServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeactivationReasonModel;
use App\Infrastructure\Persistence\Eloquent\Models\AccountDeletionModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\Support\LiteralMailLine;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * To the owner of an account the administration deactivated, when it chose to tell them. By mail only, and
 * only while the account is deactivated: nobody can sign in to it to read the bell. Whoever asked to leave, or
 * left for lack of use, has a mail of their own (AccountDeletionRequestedNotification) and never gets this one.
 */
final class AccountDeactivatedNotification extends DecisionNotification
{
    private ?AccountDeactivationReasonModel $deactivation = null;

    public function via(): array
    {
        return ['mail'];
    }

    protected function standsFor(UserModel $person): bool
    {
        // Gone when the account came back or was anonymized; another one when it was deactivated again
        $this->deactivation = AccountDeactivationReasonModel::query()->whereKey($this->decisionId)->where('user_id', (string) $person->id)->first();

        return $person->trashed()
            && $this->deactivation instanceof AccountDeactivationReasonModel
            && AccountDeletionModel::query()->where('user_id', (string) $person->id)->doesntExist();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $site = app(SiteBrandingServiceInterface::class)->siteName();
        $deactivation = $this->deactivation ?? AccountDeactivationReasonModel::query()->findOrFail($this->decisionId);

        return $this->explain(
            (new MailMessage)
                ->subject(__('moderation.account_deactivated.subject', ['site' => $site]))
                ->line(LiteralMailLine::translated('moderation.account_deactivated.body', ['site' => $site])),
            $deactivation->reason,
        );
    }
}
