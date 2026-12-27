<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Support\LivewireCaller;
use Closure;
use Illuminate\Http\Request;
use Livewire\Exceptions\MaxNestingDepthExceededException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Refuses a Livewire request that asks for more work than a page of the panel ever needs, before any
 * component is touched (core#1351). By then the body has been received and parsed: this bounds what
 * is done with it, not what is read. It adds to Livewire's own limits (`livewire.payload`) how many
 * changes a request carries, fewer from somebody who cannot open the panel, and how large theirs may
 * be. The depth of a path is Livewire's own limit, with its own answer, checked here earlier. Each is off
 * with null.
 *
 * The panel explains each refusal by its status (AdminPanelProvider): 400 too many changes, 401 the
 * session is over, 403 no access, 413 the page is too large (bootstrap/app.php), 422 too many levels, 429 too many requests.
 */
final class LimitLivewireRequests
{
    /** Enough of a refused path to recognise it */
    private const int SHOWN_PATH = 100;

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $caller = LivewireCaller::of($request);

        if ($caller !== LivewireCaller::PanelUser) {
            $this->checkSize($request, $caller);
        }

        $this->checkUpdates($request->input('components'), $caller);

        $response = $next($request);

        // A page of the panel refuses a guest with a 403, as it does somebody without permission. The
        // guest had to sign in to have that page open: what happened is that the session is over
        if ($caller === LivewireCaller::Guest && $response->getStatusCode() === Response::HTTP_FORBIDDEN) {
            throw $this->refusal($caller);
        }

        return $response;
    }

    private function checkSize(Request $request, LivewireCaller $caller): void
    {
        $maxSize = config('livewire.payload.outsider_max_size');

        // Only a page of the panel sends this much, open since before the session or the access was lost
        if (is_int($maxSize) && strlen($request->getContent()) > $maxSize) {
            throw $this->refusal($caller);
        }
    }

    private function refusal(LivewireCaller $caller): HttpException
    {
        return $caller === LivewireCaller::Guest
            ? new HttpException(Response::HTTP_UNAUTHORIZED, 'The session is over.')
            : new HttpException(Response::HTTP_FORBIDDEN, 'This account cannot open the panel.');
    }

    private function checkUpdates(mixed $components, LivewireCaller $caller): void
    {
        $maxUpdates = config($caller === LivewireCaller::PanelUser ? 'livewire.payload.max_updates' : 'livewire.payload.outsider_max_updates');
        $maxDepth = config('livewire.payload.max_nesting_depth');
        $count = 0;

        // Anything with another shape is left to Livewire, which answers 404
        foreach (is_array($components) ? $components : [] as $component) {
            $updates = is_array($component) ? ($component['updates'] ?? null) : null;

            if (! is_array($updates)) {
                continue;
            }

            $count += count($updates);

            if (is_int($maxUpdates) && $count > $maxUpdates) {
                throw $caller === LivewireCaller::PanelUser
                    ? new HttpException(Response::HTTP_BAD_REQUEST, 'Too many changes in one request.')
                    : $this->refusal($caller);
            }

            foreach (is_int($maxDepth) ? array_keys($updates) : [] as $path) {
                if (substr_count((string) $path, '.') >= $maxDepth) {
                    throw new MaxNestingDepthExceededException(substr((string) $path, 0, self::SHOWN_PATH), $maxDepth);
                }
            }
        }
    }
}
