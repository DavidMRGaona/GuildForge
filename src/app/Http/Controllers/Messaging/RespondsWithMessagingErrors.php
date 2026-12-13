<?php

declare(strict_types=1);

namespace App\Http\Controllers\Messaging;

use App\Domain\Messaging\Exceptions\ConversationNotFoundException;
use App\Domain\Messaging\Exceptions\ConversationRefusedException;
use App\Domain\Messaging\Exceptions\InvalidMessageException;
use App\Domain\Messaging\MessagingRules;
use Closure;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Turns messaging's domain refusals into answers: a conversation the person may not read is the
 * same 404 as one that does not exist; a refusal or an invalid text is a validation error (JSON
 * 422, or back to the form for page visits), worded without naming anybody.
 */
trait RespondsWithMessagingErrors
{
    /**
     * @template T
     *
     * @param  Closure(): T  $action
     * @return T
     */
    private function guarded(Closure $action, string $refusalField = 'conversation'): mixed
    {
        try {
            return $action();
        } catch (ConversationNotFoundException) {
            throw new NotFoundHttpException;
        } catch (ConversationRefusedException $e) {
            throw ValidationException::withMessages([$refusalField => __('messaging.refusals.'.$e->reason)]);
        } catch (InvalidMessageException $e) {
            $limit = $e->limit ?? MessagingRules::MAX_TITLE_LENGTH;

            throw ValidationException::withMessages([$e->field => __('messaging.invalid.'.$e->reason, ['limit' => $limit])]);
        }
    }
}
