<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences;

use App\Application\Mail\Services\MailSubjectLinkMuteInterface;
use App\Domain\Mail\Repositories\MailSubjectMuteRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

final readonly class MailSubjectLinkMute implements MailSubjectLinkMuteInterface
{
    public function __construct(
        private MailSubjectMuteRepositoryInterface $mutes,
    ) {}

    public function mute(object $user, string $type, string $id, ?string $typeLabel): void
    {
        if ($user instanceof UserModel) {
            $this->mutes->mute(UserId::fromString($user->id), $type, $id, null, $typeLabel);
        }
    }
}
