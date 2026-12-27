<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Livewire\Exceptions\MaxNestingDepthExceededException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Refuses a Livewire request that asks for more work than a page of the panel ever needs, before
 * anything of it is processed (core#1351). It adds to Livewire's own limits (`livewire.payload`):
 * how many changes a request carries and how large it may be without signing in. The depth of a path
 * is Livewire's own limit, with its own answer, checked here earlier. Each is off with null.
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
        $guestMaxSize = config('livewire.payload.guest_max_size');

        if (is_int($guestMaxSize) && $request->user() === null && strlen($request->getContent()) > $guestMaxSize) {
            throw new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'The request is too large.');
        }

        $this->checkUpdates($request->input('components'));

        return $next($request);
    }

    private function checkUpdates(mixed $components): void
    {
        $maxUpdates = config('livewire.payload.max_updates');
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
                throw new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'Too many changes in one request.');
            }

            foreach (is_int($maxDepth) ? array_keys($updates) : [] as $path) {
                if (substr_count((string) $path, '.') >= $maxDepth) {
                    throw new MaxNestingDepthExceededException(substr((string) $path, 0, self::SHOWN_PATH), $maxDepth);
                }
            }
        }
    }
}
