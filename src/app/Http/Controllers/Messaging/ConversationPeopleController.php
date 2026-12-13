<?php

declare(strict_types=1);

namespace App\Http\Controllers\Messaging;

use App\Application\Messaging\DTOs\PersonDTO;
use App\Application\Messaging\Services\ConversationAccessInterface;
use App\Application\Messaging\Services\MessagingPeopleInterface;
use App\Application\Messaging\Services\PrivateMessagesInterface;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Http\Controllers\Controller;
use App\Http\Requests\Messaging\AddPeopleRequest;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who is in a free conversation: finding people to write to (by public name only), adding them and
 * leaving.
 */
final class ConversationPeopleController extends Controller
{
    use RespondsWithMessagingErrors;

    public function __construct(
        private readonly MessagingPeopleInterface $people,
        private readonly PrivateMessagesInterface $messages,
        private readonly ConversationAccessInterface $access,
    ) {}

    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'conversacion' => ['nullable', 'string', 'max:64'],
        ]);
        $query = (string) ($validated['q'] ?? '');
        $conversation = isset($validated['conversacion']) ? ConversationId::tryFrom((string) $validated['conversacion']) : null;
        $user = $this->user($request);

        // Searching to add people only in a conversation the person reads
        if ($conversation instanceof ConversationId && ! $this->access->canRead((string) $user->id, $conversation)) {
            throw new NotFoundHttpException;
        }

        $people = $this->people->search($user, $query, $conversation);

        return response()->json(['people' => array_map(static fn (PersonDTO $person): array => $person->toArray(), $people)])
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(AddPeopleRequest $request, string $conversation): RedirectResponse
    {
        $id = ConversationId::tryFrom($conversation) ?? throw new NotFoundHttpException;
        $this->guarded(fn () => $this->messages->addPeople($this->user($request), $id, $request->handles()), 'recipients');

        return redirect()->route('messages.show', ['conversation' => $id->value]);
    }

    public function leave(Request $request, string $conversation): RedirectResponse
    {
        $id = ConversationId::tryFrom($conversation) ?? throw new NotFoundHttpException;
        $this->guarded(fn () => $this->messages->leave($this->user($request), $id));

        return redirect()->route('messages.index');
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
