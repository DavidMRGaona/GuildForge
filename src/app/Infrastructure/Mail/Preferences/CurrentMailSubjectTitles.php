<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences;

use App\Application\Activity\DTOs\ActivitySourceRegistrationDTO;
use App\Application\Activity\Services\ActivityReaderInterface;
use App\Application\Activity\Services\ActivitySourceRegistryInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Domain\Activity\ActivityIdentifierRule;
use App\Domain\Mail\ValueObjects\MutedMailSubject;
use App\Domain\Proposals\Enums\ProposalType;
use App\Infrastructure\EventChanges\EventMailSubject;
use App\Infrastructure\Messaging\Services\ConversationMailSubject;
use App\Infrastructure\Messaging\Services\ConversationReaders;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Proposals\Listeners\ResolveProposalReviewNotices;
use App\Infrastructure\Support\DailyWarnings;
use App\Notifications\Messaging\MessageReportedNotification;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The titles muted things have now, as the person may read them (core#1206, core#1228): read when
 * they are shown, since a stored one may name somebody whose data was erased since. The core names
 * its own things, each with the rule of the page it belongs to; a module's come from its source of
 * titles (core#1229) or, without one for the type, from its activity source of the same type, and
 * both decide for the person too. What a source of titles leaves out is not asked for elsewhere.
 * Nothing here knows a module by name: a type nobody registers has only the title stored when it
 * was muted.
 */
final readonly class CurrentMailSubjectTitles
{
    /** The core's own types; a module's are asked to its sources */
    private const array CORE_TYPES = [
        EventMailSubject::TYPE,
        ResolveProposalReviewNotices::SUBJECT_TYPE,
        ConversationMailSubject::TYPE,
        MessageReportedNotification::SUBJECT_TYPE,
    ];

    private DailyWarnings $warnings;

    public function __construct(
        private AuthorizationServiceInterface $authorization,
        private ConversationReaders $conversationReaders,
        private ConversationMailSubject $conversationSubjects,
        private ModuleMailSubjectTitles $modules,
        private ActivityReaderInterface $activity,
        private ActivitySourceRegistryInterface $activitySources,
        Container $container,
    ) {
        $this->warnings = new DailyWarnings('mail_subject_titles:warned:', static fn (): Cache => $container->make(Cache::class));
    }

    /**
     * Whether titles of the type are read when shown, so none has to be stored. True for a source
     * that is registered but failing: its things show no title rather than one that may be old.
     */
    public function reads(string $type): bool
    {
        return in_array($type, self::CORE_TYPES, true)
            || $this->modules->answersFor($type)
            || $this->activitySources->find($type) instanceof ActivitySourceRegistrationDTO
            || $this->activitySources->isUnavailable($type);
    }

    /**
     * The same things in the same order, with the title of now, or none when the person may not
     * read it or it cannot be read. Those of a type nobody reads keep the stored one.
     *
     * @param  list<MutedMailSubject>  $muted
     * @return list<MutedMailSubject>
     */
    public function refresh(UserModel $user, array $muted): array
    {
        /** @var array<string, array<string, true>> $asked */
        $asked = [];
        foreach ($muted as $subject) {
            $asked[$subject->type][$subject->id] = true;
        }

        /** @var array<string, array<string, string>|null> $titles  null for a type nobody reads */
        $titles = [];
        foreach ($asked as $type => $ids) {
            // PHP turns numeric ids into int keys
            $titles[$type] = $this->reads($type) ? $this->read($user, $type, array_map(strval(...), array_keys($ids))) : null;
        }

        return array_map(static fn (MutedMailSubject $subject): MutedMailSubject => $titles[$subject->type] === null
            ? $subject
            : $subject->titled($titles[$subject->type][$subject->id] ?? null), $muted);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> only those with a title, by the id asked for
     */
    private function read(UserModel $user, string $type, array $ids): array
    {
        try {
            $titles = match ($type) {
                EventMailSubject::TYPE => $this->events($ids),
                ResolveProposalReviewNotices::SUBJECT_TYPE => $this->proposals($user, $ids),
                ConversationMailSubject::TYPE => $this->conversations($user, $ids),
                MessageReportedNotification::SUBJECT_TYPE => array_fill_keys($ids, (string) __('messaging.reports.subject_label')),
                default => $this->modules->answersFor($type)
                    ? $this->modules->read($type, $ids, $user)
                    : $this->described($user, $type, $ids),
            };
        } catch (Throwable $exception) {
            // The class alone: the message may carry a title or somebody's data
            $this->warnings->warn($type.'|'.$exception::class, 'Could not read the titles of muted things; they show none.', [
                'type' => $type,
                'exception' => $exception::class,
            ]);

            return [];
        }

        return array_filter(
            array_map(fn (string $title): ?string => $this->label($type, $title), $titles),
            static fn (?string $label): bool => $label !== null,
        );
    }

    /**
     * On one line and cut, as any other title of a subject; null when nothing of it can be shown.
     */
    private function label(string $type, string $title): ?string
    {
        try {
            return (new MailSubjectDTO($type, 'title', $title))->label;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function events(array $ids): array
    {
        $titles = EventModel::query()->whereKey($this->uuids($ids))->where('is_published', true)->pluck('title', 'id')->all();

        return $this->byAskedId($ids, $titles);
    }

    /**
     * Named to its author, or to whoever gets it to review; a draft never sent is its author's alone.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function proposals(UserModel $user, array $ids): array
    {
        $titles = [];

        foreach (ProposalType::cases() as $type) {
            $contents = match ($type) {
                ProposalType::Event => EventModel::query()->includingUnsubmittedProposals()->whereKey($this->uuids($ids))->get(),
                ProposalType::Article => ArticleModel::query()->includingUnsubmittedProposals()->whereKey($this->uuids($ids))->get(),
            };

            foreach ($contents as $content) {
                $mayRead = $content->proposed_by === $user->id
                    || ($content->proposed_by !== null && ! $content->isUnsubmittedProposal() && $this->authorization->can($user, $type->reviewPermission()));

                if ($mayRead) {
                    $titles[(string) $content->id] = $content->title;
                }
            }
        }

        return $this->byAskedId($ids, $titles);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function conversations(UserModel $user, array $ids): array
    {
        // The rule of ConversationAccessInterface::canRead(), asked for all of them at once
        $readable = array_map(strval(...), array_keys($this->conversationReaders->readAsIn($user->id, $this->uuids($ids))));

        return $readable === [] ? [] : $this->byAskedId($ids, $this->conversationSubjects->labels($readable));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    private function described(UserModel $user, string $type, array $ids): array
    {
        $described = $this->activity->describe($type, $ids, $user);
        $titles = [];

        foreach ($ids as $id) {
            $stableId = ActivityIdentifierRule::stableId($id);
            $title = $stableId === null ? null : $described->find($stableId)?->title;

            if ($title !== null) {
                $titles[$id] = $title;
            }
        }

        return $titles;
    }

    /**
     * PostgreSQL refuses to compare a uuid with anything else.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function uuids(array $ids): array
    {
        return array_values(array_filter($ids, Str::isUuid(...)));
    }

    /**
     * @param  list<string>  $ids
     * @param  array<array-key, mixed>  $titles  by the id the database gives, in lower case
     * @return array<string, string>
     */
    private function byAskedId(array $ids, array $titles): array
    {
        $found = [];

        foreach ($ids as $id) {
            $title = $titles[strtolower($id)] ?? null;

            if (is_string($title)) {
                $found[$id] = $title;
            }
        }

        return $found;
    }
}
