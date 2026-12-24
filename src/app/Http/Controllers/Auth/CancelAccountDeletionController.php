<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Application\AccountDeletion\DTOs\AccountDeletionDTO;
use App\Application\AccountDeletion\Services\AccountDeletionInterface;
use App\Application\Seo\DTOs\SeoPageDTO;
use App\Application\Seo\Services\SeoMetadataFactoryInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page the mail of an account deletion links to (core#1057, `/cuenta/baja/{deletion}`, signed until
 * the day the data goes). Opening it only asks to confirm, because mail readers open the links of a
 * mail; confirming brings the account back and signs nobody in. The signature is the only credential,
 * and it acts on the deletion of the link whoever is signed in. Any link that no longer works gets the
 * same page and the same answer, which says nothing about the account.
 */
final class CancelAccountDeletionController extends Controller
{
    /** Flashed with the id of the deletion just cancelled, for the page that says so */
    private const string CANCELLED = 'account_deletion_cancelled';

    public function __construct(
        private readonly AccountDeletionInterface $deletions,
        private readonly TimezoneServiceInterface $timezone,
        private readonly SeoMetadataFactoryInterface $seo,
    ) {}

    public function show(Request $request, string $deletion): Response
    {
        $pending = $request->hasValidSignature() ? $this->deletions->cancellable($deletion) : null;
        $waits = $pending instanceof AccountDeletionDTO;
        $cancelled = $request->session()->get(self::CANCELLED) === $deletion;

        $response = Inertia::render('Auth/CancelAccountDeletion', [
            'cancelled' => $cancelled,
            // Until when it can be cancelled; null when the link no longer works
            'dueAt' => $waits ? $this->timezone->iso($pending->dueAt) : null,
            // The same signed address, as it came
            'actionUrl' => $waits ? $request->getRequestUri() : null,
            'seo' => $this->seo->forPage(new SeoPageDTO(
                title: (string) __('seo.titles.cancel_account_deletion'),
                noindex: true,
            ))->toArray(),
        ])->toResponse($request);

        $response->setStatusCode($waits || $cancelled ? Response::HTTP_OK : Response::HTTP_GONE);
        // The address carries the signature: keep it out of shared caches
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function store(Request $request, string $deletion): RedirectResponse
    {
        // Either way its own page says what happened: the account is back, or the link no longer works
        $response = redirect()->to($request->getRequestUri());

        return $request->hasValidSignature() && $this->deletions->cancel($deletion)
            ? $response->with(self::CANCELLED, $deletion)
            : $response;
    }
}
