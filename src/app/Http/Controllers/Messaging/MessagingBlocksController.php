<?php

declare(strict_types=1);

namespace App\Http\Controllers\Messaging;

use App\Application\Messaging\Services\PersonalMessagingInterface;
use App\Domain\Messaging\Enums\WhoCanWrite;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Http\Controllers\Controller;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What a person decides about their own private messages (core#903): whom they block and who may
 * write to them. Page visits go back where they came from; JSON callers (the forum's «Ignorar»)
 * get 204. A block is silent: nothing here tells anybody else.
 */
final class MessagingBlocksController extends Controller
{
    use RespondsWithMessagingErrors;

    public function __construct(private readonly PersonalMessagingInterface $personal) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['blocked' => $this->personal->settingsFor($this->user($request))->toArray()['blocked']])
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): Response
    {
        $handle = (string) $request->validate(['handle' => ['required', 'string', 'max:64']])['handle'];
        $this->guarded(fn () => $this->personal->blockByHandle($this->user($request), $handle), 'handle');

        return $this->done($request);
    }

    public function destroy(Request $request, string $target): Response
    {
        $this->personal->unblock($this->user($request), $target);

        return $this->done($request);
    }

    public function blockInConversation(Request $request, string $conversation): Response
    {
        $id = ConversationId::tryFrom($conversation) ?? throw new NotFoundHttpException;
        $this->guarded(fn () => $this->personal->blockInConversation($this->user($request), $id));

        return $this->done($request);
    }

    public function preference(Request $request): Response
    {
        $value = (string) $request->validate([
            'whoCanWrite' => ['required', 'string', Rule::enum(WhoCanWrite::class)],
        ])['whoCanWrite'];
        $this->personal->savePreference($this->user($request), WhoCanWrite::from($value));

        return $this->done($request);
    }

    private function done(Request $request): RedirectResponse|Response
    {
        if ($request->expectsJson() && ! $request->hasHeader('X-Inertia')) {
            return response()->noContent();
        }

        return back();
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
