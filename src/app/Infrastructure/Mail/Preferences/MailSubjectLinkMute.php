<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences;

use App\Application\Mail\Services\MailSubjectLinkMuteInterface;
use App\Domain\Mail\Repositories\MailSubjectMuteRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class MailSubjectLinkMute implements MailSubjectLinkMuteInterface
{
    public function __construct(
        private MailSubjectMuteRepositoryInterface $mutes,
        private CurrentMailSubjectTitle $titles,
    ) {}

    public function mute(object $user, string $type, string $id, ?string $typeLabel): void
    {
        if (! $user instanceof UserModel) {
            return;
        }

        $userId = UserId::fromString($user->id);
        // Muted before asking for the title: a read that fails or never ends costs the title alone
        $this->mutes->mute($userId, $type, $id, null, $typeLabel);

        try {
            $title = $this->titles->for($user, $type, $id);

            if ($title !== null) {
                // Only a mute still there: one forgotten meanwhile, because the thing was erased,
                // does not come back with the title read before
                $this->mutes->rename($userId, $type, $id, $title);
            }
        } catch (Throwable $exception) {
            // The class alone: the message may carry the title or somebody's data
            Log::warning('Could not read the title of a muted thing; it is muted without one.', [
                'type' => $type,
                'exception' => $exception::class,
            ]);
        }
    }
}
