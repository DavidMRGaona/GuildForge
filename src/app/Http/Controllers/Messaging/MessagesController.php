<?php

declare(strict_types=1);

namespace App\Http\Controllers\Messaging;

use App\Application\DTOs\Response\PaginatedResponseDTO;
use App\Application\Messaging\DTOs\ConversationSummaryDTO;
use App\Application\Messaging\DTOs\EntryDTO;
use App\Application\Messaging\DTOs\PersonDTO;
use App\Application\Messaging\Services\ConversationNoticesInterface;
use App\Application\Messaging\Services\ConversationReaderInterface;
use App\Application\Messaging\Services\MessagingPeopleInterface;
use App\Application\Messaging\Services\PersonalMessagingInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Application\Seo\DTOs\SeoPageDTO;
use App\Application\Seo\Services\SeoMetadataFactoryInterface;
use App\Domain\Messaging\MessagingRules;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Http\Controllers\Controller;
use App\Http\Requests\Messaging\StoreConversationRequest;
use App\Infrastructure\Messaging\Realtime\MessagingRealtime;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The person's own private conversations (core#902): the inbox, the header's counter, a new
 * conversation and one thread. Only participants ever get anything of a conversation; for anybody
 * else it does not exist.
 */
final class MessagesController extends Controller
{
    use RespondsWithMessagingErrors;

    /** Value of `?filtro=` that lists only conversations with something unread */
    public const string UNREAD_FILTER = 'sin-leer';

    public function __construct(
        private readonly ConversationReaderInterface $reader,
        private readonly PrivateMessagesInterface $messages,
        private readonly PersonalMessagingInterface $personal,
        private readonly ConversationNoticesInterface $notices,
        private readonly MessagingPeopleInterface $people,
        private readonly SeoMetadataFactoryInterface $seo,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->user($request);
        $onlyUnread = $request->query('filtro') === self::UNREAD_FILTER;
        $page = max(1, (int) $request->query('page', '1'));
        $inbox = $this->reader->inbox($user, $page, $onlyUnread);

        // Private: the browser keeps this page in its history only encrypted (cleared on signing out)
        Inertia::encryptHistory();

        return Inertia::render('Messaging/Index', [
            'filter' => $onlyUnread ? 'unread' : 'all',
            'conversations' => PaginatedResponseDTO::create(
                data: array_map(static fn (ConversationSummaryDTO $row): array => $row->toArray(), $inbox->rows),
                currentPage: $inbox->page,
                total: $inbox->total,
                perPage: $inbox->perPage,
                baseUrl: url()->current(),
                query: $request->query(),
            )->toArray(),
            'canStart' => $this->startRefusal($user) === null,
            'seo' => $this->seo->forPage(new SeoPageDTO(title: (string) __('messaging.title'), noindex: true))->toArray(),
        ]);
    }

    public function counter(Request $request): JsonResponse
    {
        return response()->json(['unread' => $this->reader->unreadCount($this->user($request))])
            ->header('Cache-Control', 'no-store, private');
    }

    public function create(Request $request): Response
    {
        $user = $this->user($request);
        $refusal = $this->startRefusal($user);
        $handle = $request->query('para');
        $preselected = $refusal === null && is_string($handle) && $handle !== ''
            ? $this->people->byHandle($user, $handle)
            : null;

        // Private: the browser keeps this page in its history only encrypted (cleared on signing out)
        Inertia::encryptHistory();

        return Inertia::render('Messaging/Create', [
            'refusal' => $refusal,
            'refusalMessage' => $refusal === null ? null : __('messaging.refusals.'.$refusal),
            'preselected' => $preselected?->toArray(),
            'startsLeft' => $this->messages->startsLeft($user),
            'limits' => [
                'people' => MessagingRules::MAX_PARTICIPANTS - 1,
                'title' => MessagingRules::MAX_TITLE_LENGTH,
                'body' => MessagingRules::MAX_BODY_LENGTH,
            ],
            'seo' => $this->seo->forPage(new SeoPageDTO(title: (string) __('messaging.new_title'), noindex: true))->toArray(),
        ]);
    }

    public function store(StoreConversationRequest $request): RedirectResponse
    {
        $user = $this->user($request);
        $title = $request->validated('title');

        $id = $this->guarded(
            fn (): ConversationId => $this->messages->start($user, is_string($title) ? $title : null, $request->handles(), (string) $request->validated('body')),
            'recipients',
        );

        return redirect()->route('messages.show', ['conversation' => $id->value]);
    }

    public function show(Request $request, string $conversation): Response
    {
        $user = $this->user($request);
        $id = ConversationId::tryFrom($conversation) ?? throw new NotFoundHttpException;
        $thread = $this->guarded(fn () => $this->reader->thread($user, $id));

        // Opening the conversation reads what it shows
        $this->guarded(fn () => $this->messages->markRead($user, $id, $thread->lastNumber));

        // Private: the browser keeps this page in its history only encrypted (cleared on signing out)
        Inertia::encryptHistory();

        return Inertia::render('Messaging/Show', [
            'conversation' => [
                'id' => $thread->id,
                'kind' => $thread->kind,
                'title' => $thread->title,
                'others' => array_map(static fn (PersonDTO $person): array => $person->toArray(), $thread->others),
                'canManagePeople' => $thread->canManagePeople,
                // About a module's thing (core#905)
                'contextLabel' => $thread->contextLabel,
                'contextUrl' => $thread->contextUrl,
                'closedReason' => $thread->closedReason,
            ],
            'thread' => [
                'conversationId' => $thread->id,
                'entries' => array_map(static fn (EntryDTO $entry): array => $entry->toArray(), $thread->entries),
                'hasOlder' => $thread->hasOlder,
                'lastNumber' => $thread->lastNumber,
                'canWrite' => $thread->write->canWrite,
                'refusal' => $thread->write->refusal === null ? null : __('messaging.refusals.'.$thread->write->refusal),
                'maxLength' => $thread->write->maxLength,
                // The conversation's channel while real time is on (core#907)
                'channel' => app(MessagingRealtime::class)->conversationChannel($thread->id),
            ],
            'canAddPeople' => $thread->canManagePeople && $this->startRefusal($user) === null,
            // The person and the others take part of the room
            'roomLeft' => max(0, MessagingRules::MAX_PARTICIPANTS - 1 - count($thread->others)),
            // «Bloquear a …» in a conversation between two (core#903)
            'canBlock' => $this->personal->canBlockIn($user, $id),
            // «Silenciar» / «Dejar de silenciar» its notices (core#904)
            'canMute' => $this->notices->canMute($user, $id),
            'muted' => $this->notices->isMuted($user, $id),
            'seo' => $this->seo->forPage(new SeoPageDTO(title: (string) __('messaging.title'), noindex: true))->toArray(),
        ]);
    }

    private function startRefusal(UserModel $user): ?string
    {
        return $this->messages->startRefusal($user);
    }

    private function user(Request $request): UserModel
    {
        $user = $request->user();
        if (! $user instanceof UserModel) {
            throw new NotFoundHttpException;
        }

        return $user;
    }
}
