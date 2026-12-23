<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences;

use App\Application\Activity\Services\ActivityReaderInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Domain\Proposals\Enums\ProposalType;
use App\Infrastructure\EventChanges\EventMailSubject;
use App\Infrastructure\Messaging\Services\ConversationMailSubject;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Proposals\Listeners\ResolveProposalReviewNotices;
use App\Notifications\Messaging\MessageReportedNotification;
use Illuminate\Support\Str;

/**
 * The title a mail subject has now, as the person may read it (core#1206); null when nobody can
 * tell. The core names its own things, each with the rule of the page it belongs to; a module's
 * come from its activity source of the same type, which decides for the person too. A type without
 * one has no title: nothing here knows a module by name.
 */
final readonly class CurrentMailSubjectTitle
{
    public function __construct(
        private AuthorizationServiceInterface $authorization,
        private ConversationAccessInterface $conversations,
        private ConversationMailSubject $conversationSubjects,
        private ActivityReaderInterface $activity,
    ) {}

    public function for(UserModel $user, string $type, string $id): ?string
    {
        $title = match ($type) {
            EventMailSubject::TYPE => $this->event($id),
            ResolveProposalReviewNotices::SUBJECT_TYPE => $this->proposal($user, $id),
            ConversationMailSubject::TYPE => $this->conversation($user, $id),
            MessageReportedNotification::SUBJECT_TYPE => (string) __('messaging.reports.subject_label'),
            default => $this->described($user, $type, $id),
        };

        // On one line and cut, as any other title of a subject
        return $title === null || trim($title) === '' ? null : (new MailSubjectDTO($type, $id, $title))->label;
    }

    private function event(string $id): ?string
    {
        return Str::isUuid($id)
            ? EventModel::query()->whereKey($id)->where('is_published', true)->first(['id', 'title'])?->title
            : null;
    }

    private function proposal(UserModel $user, string $id): ?string
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        foreach (ProposalType::cases() as $type) {
            $content = match ($type) {
                ProposalType::Event => EventModel::query()->includingUnsubmittedProposals()->whereKey($id)->first(),
                ProposalType::Article => ArticleModel::query()->includingUnsubmittedProposals()->whereKey($id)->first(),
            };

            if ($content === null) {
                continue;
            }

            // Its author, or whoever gets it to review; a draft never sent is its author's alone
            $mayRead = $content->proposed_by === $user->id
                || ($content->proposed_by !== null && ! $content->isUnsubmittedProposal() && $this->authorization->can($user, $type->reviewPermission()));

            return $mayRead ? $content->title : null;
        }

        return null;
    }

    private function conversation(UserModel $user, string $id): ?string
    {
        $conversation = ConversationId::tryFrom($id);

        return $conversation instanceof ConversationId && $this->conversations->canRead($user->id, $conversation)
            ? $this->conversationSubjects->of($conversation->value)->label
            : null;
    }

    private function described(UserModel $user, string $type, string $id): ?string
    {
        $subjectId = ActivityIdentifierRule::stableId($id);

        return $subjectId === null ? null : $this->activity->describe($type, [$subjectId], $user)->find($subjectId)?->title;
    }
}
