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
    ) {}

    public function mutedFor(object $user): array
    {
        if (! $user instanceof UserModel) {
            return [];
        }

        $muted = $this->mutes->mutedFor(UserId::fromString($user->id));

        // A muted conversation names its title or the people in it (core#904): nothing of private
        // messages shows while somebody impersonates the person
        return $this->impersonation->isActive()
            ? array_values(array_filter($muted, static fn (MutedMailSubject $subject): bool => $subject->type !== ConversationMailSubject::TYPE))
            : $muted;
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

        $this->mutes->mute(UserId::fromString($user->id), $subject->type, $subject->id, $subject->label, $subject->typeLabel);
    }

    public function unmute(object $user, string $type, string $id): ?MutedMailSubject
    {
        return $user instanceof UserModel ? $this->mutes->unmute(UserId::fromString($user->id), $type, $id) : null;
    }

    public function forgetSubject(string $type, string $id): void
    {
        $this->mutes->forgetSubject($type, $id);
        // The lines kept for the daily digest would lead nowhere (core#681). Before the notices, the
        // order of an erasure (NoticesNamingPeople), so the two never wait for each other
        $this->digestItems->deleteForSubject($type, $id);
        // Nor would its notices in the notification centre (core#491)
        $this->siteNotifications->deleteForSubject($type, $id);
    }
}
