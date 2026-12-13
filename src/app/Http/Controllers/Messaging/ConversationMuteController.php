<?php

declare(strict_types=1);

namespace App\Http\Controllers\Messaging;

use App\Application\Messaging\Services\ConversationNoticesInterface;
use App\Domain\Messaging\ValueObjects\ConversationId;
use App\Http\Controllers\Controller;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * «Silenciar» and «Dejar de silenciar» from a conversation's thread (core#904): the same mute as the
 * mail's footer, for that conversation only.
 */
final class ConversationMuteController extends Controller
{
    use RespondsWithMessagingErrors;

    public function __construct(
        private readonly ConversationNoticesInterface $notices,
    ) {}

    public function store(Request $request, string $conversation): RedirectResponse
    {
        $id = ConversationId::tryFrom($conversation) ?? throw new NotFoundHttpException;
        $this->guarded(fn () => $this->notices->mute($this->user($request), $id));

        return back();
    }

    public function destroy(Request $request, string $conversation): RedirectResponse
    {
        $id = ConversationId::tryFrom($conversation) ?? throw new NotFoundHttpException;
        $this->guarded(fn () => $this->notices->unmute($this->user($request), $id));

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
