<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Domain\Mail\Repositories\MailDigestItemRepositoryInterface;
use App\Domain\Mail\Repositories\MailSubjectMuteRepositoryInterface;
use App\Domain\Mail\ValueObjects\MutedMailSubject;
use App\Domain\SiteNotifications\Repositories\SiteNotificationRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Messaging\Services\ConversationMailSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

final readonly class MailSubjectMuteService implements MailSubjectMuteServiceInterface
{
    public function __construct(
        private MailSubjectMuteRepositoryInterface $mutes,
        private SiteNotificationRepositoryInterface $siteNotifications,
        private MailDigestItemRepositoryInterface $digestItems,
        private ImpersonationContextInterface $impersonation,
        private CurrentMailSubjectTitles $titles,
    ) {}

    public function mutedFor(object $user): array
    {
        if (! $user instanceof UserModel) {
            return [];
        }

        $muted = $this->mutes->mutedFor(UserId::fromString($user->id));

        // A muted conversation names its title or the people in it (core#904): nothing of private
        // messages shows while somebody impersonates the person
        if ($this->impersonation->isActive()) {
            $muted = array_values(array_filter($muted, static fn (MutedMailSubject $subject): bool => $subject->type !== ConversationMailSubject::TYPE));
        }

        return $this->titles->refresh($user, $muted);
    }

    public function isMuted(object $user, MailSubjectDTO $subject): bool
    {
        return $user instanceof UserModel
            && $this->mutes->isMuted(UserId::fromString($user->id), $subject->type, $subject->id);
    }

    public function mute(object $user, MailSubjectDTO $subject): void
    {
        if (! $user instanceof UserModel) {
            return;
        }

        // A title read when it is shown is not kept: it may name somebody who erases their data later
        $label = $this->titles->reads($subject->type) ? null : $subject->label;
        $this->mutes->mute(UserId::fromString($user->id), $subject->type, $subject->id, $label, $subject->typeLabel);
    }

    public function unmute(object $user, string $type, string $id): ?MutedMailSubject
    {
        $removed = $user instanceof UserModel ? $this->mutes->unmute(UserId::fromString($user->id), $type, $id) : null;

        return $removed instanceof MutedMailSubject ? $this->titles->refresh($user, [$removed])[0] : null;
    }

    public function forgetSubject(string $type, string $id): void
    {
        $this->mutes->forgetSubject($type, $id);
        // The lines kept for the daily digest would lead nowhere (core#681). Before the notices,
        // the order NoticesNamingPeople follows too, so the two seldom wait for each other
        $this->digestItems->deleteForSubject($type, $id);
        // Nor would its notices in the notification centre (core#491)
        $this->siteNotifications->deleteForSubject($type, $id);
    }
}
