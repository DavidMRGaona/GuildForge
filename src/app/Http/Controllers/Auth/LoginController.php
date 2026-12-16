<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Application\DTOs\LoginAttemptOutcome;
use App\Application\Seo\DTOs\SeoPageDTO;
use App\Application\Seo\Services\SeoMetadataFactoryInterface;
use App\Application\Services\AuthServiceInterface;
use App\Application\TwoFactor\Services\PendingTwoFactorLoginInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class LoginController extends Controller
{
    public function __construct(
        private readonly AuthServiceInterface $authService,
        private readonly SeoMetadataFactoryInterface $seo,
        private readonly PendingTwoFactorLoginInterface $pendingLogins,
        private readonly UsagePublisherInterface $usage,
    ) {}

    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'seo' => $this->seo->forPage(new SeoPageDTO(
                title: (string) __('seo.titles.login'),
                noindex: true,
            ))->toArray(),
        ]);
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $credentials = $request->validated();
        // A plain form sends "1": the rule accepts it, but the service takes a bool
        $remember = $request->boolean('remember');

        $attempt = $this->authService->attemptLogin($credentials['email'], $credentials['password'], $remember);

        if ($attempt->outcome === LoginAttemptOutcome::TwoFactorRequired && $attempt->userId !== null) {
            // Nobody is signed in yet; begin() gives the session a new id
            $this->pendingLogins->begin($request->session(), $attempt->userId, $remember);

            return redirect()->route('login.two-factor');
        }

        if ($attempt->outcome !== LoginAttemptOutcome::SignedIn) {
            throw ValidationException::withMessages([
                'email' => [__('auth.failed')],
            ]);
        }

        $request->session()->regenerate();
        // Here and not in the service: signing up also signs the new account in, and that is no sign-in
        $this->usage->record('core.auth.signed_in', ['method' => 'password']);

        return redirect()->intended(route('home'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->authService->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        // Pages kept encrypted in the browser's history (private messages) become unreadable
        Inertia::clearHistory();

        return redirect()->route('home');
    }
}
