<?php

declare(strict_types=1);

namespace App\Http\Controllers\Messaging;

use App\Application\Messaging\DTOs\EntryDTO;
use App\Application\Messaging\Services\ConversationReaderInterface;
use App\Application\Messaging\Services\MessageReportsInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Http\Controllers\Controller;
use App\Http\Requests\Messaging\MarkReadRequest;
use App\Http\Requests\Messaging\PostMessageRequest;
use App\Http\Requests\Messaging\ReportMessageRequest;
use App\Infrastructure\Messaging\Realtime\MessagingRealtime;
use App\Infrastructure\Persistence\Eloquent\Models\MessagingEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The entries of one conversation, as JSON for the thread: older ones and what came since, writing,
 * marking read and deleting one's own message. Answers are never cached.
 */
final class ConversationEntriesController extends Controller
{
    use RespondsWithMessagingErrors;

    public function __construct(
        private readonly ConversationReaderInterface $reader,
        private readonly PrivateMessagesInterface $messages,
        private readonly MessageReportsInterface $reports,
    ) {}

    public function index(Request $request, string $conversation): JsonResponse
    {
        $id = $this->conversation($conversation);
        $validated = $request->validate([
            'antes' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'despues' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
        ]);
        $before = isset($validated['antes']) ? (int) $validated['antes'] : null;
        $after = isset($validated['despues']) ? (int) $validated['despues'] : null;

        $page = $this->guarded(fn () => $this->reader->entries($this->user($request), $id, $before, $after));

        return $this->noStore(response()->json($page->toArray()));
    }

    /**
     * The first (or any) message in the conversation about a module's thing (core#905): it opens the
     * conversation when there is none. The answer names it, so the embedded thread follows it.
     */
    public function storeInContext(PostMessageRequest $request, string $type, string $contextId): JsonResponse
    {
        $user = $this->user($request);
        $entry = $this->guarded(fn (): EntryDTO => $this->messages->postInContext($user, $type, $contextId, $request->body()), 'body');
        $conversationId = (string) MessagingEntryModel::query()->whereKey($entry->id)->value('conversation_id');

        $after = $request->shownThrough();
        $since = $after === null ? [] : $this->reader->entries($user, ConversationId::fromString($conversationId), null, $after)->entries;

        return $this->noStore(response()->json([
            'conversationId' => $conversationId,
            // What the embedded thread listens to from now on (core#907)
            'channel' => app(MessagingRealtime::class)->conversationChannel($conversationId),
            'entry' => $entry->toArray(),
            'entries' => array_map(static fn (EntryDTO $shown): array => $shown->toArray(), $since),
        ], 201));
    }

    public function store(PostMessageRequest $request, string $conversation): JsonResponse
    {
        $id = $this->conversation($conversation);
        $user = $this->user($request);
        $entry = $this->guarded(fn (): EntryDTO => $this->messages->post($user, $id, $request->body()), 'body');

        // What others wrote since the page last showed, so it never goes unseen behind the reply
        $after = $request->shownThrough();
        $since = $after === null ? [] : $this->reader->entries($user, $id, null, $after)->entries;

        return $this->noStore(response()->json([
            'entry' => $entry->toArray(),
            'entries' => array_map(static fn (EntryDTO $shown): array => $shown->toArray(), $since),
        ], 201));
    }

    public function read(MarkReadRequest $request, string $conversation): Response
    {
        $id = $this->conversation($conversation);
        $this->guarded(fn () => $this->messages->markRead($this->user($request), $id, $request->through()));

        return response()->noContent();
    }

    /**
     * Report somebody else's message (core#906); the answer says nothing but that it was taken.
     */
    public function report(ReportMessageRequest $request, string $entry): JsonResponse
    {
        $this->guarded(fn () => $this->reports->report($this->user($request), $entry, $request->reason(), $request->note()), 'reason');

        return $this->noStore(response()->json(['reported' => true], 201));
    }

    public function destroy(Request $request, string $entry): JsonResponse
    {
        $deleted = $this->guarded(fn (): EntryDTO => $this->messages->deleteMessage($this->user($request), $entry), 'entry');

        return $this->noStore(response()->json(['entry' => $deleted->toArray()]));
    }

    private function conversation(string $value): ConversationId
    {
        return ConversationId::tryFrom($value) ?? throw new NotFoundHttpException;
    }

    private function noStore(JsonResponse $response): JsonResponse
    {
        return $response->header('Cache-Control', 'no-store, private');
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
