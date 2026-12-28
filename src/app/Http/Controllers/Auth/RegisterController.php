<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Application\DTOs\CreateUserDTO;
use App\Application\Registration\DTOs\RegistrationFieldDTO;
use App\Application\Registration\Services\RegistrationFieldRegistryInterface;
use App\Application\Registration\Services\RegistrationLegalInterface;
use App\Application\Seo\DTOs\SeoPageDTO;
use App\Application\Seo\Services\SeoMetadataFactoryInterface;
use App\Application\Services\AuthServiceInterface;
use App\Application\Services\EmailVerificationPolicyInterface;
use App\Domain\Registration\Exceptions\TermsNotAcceptedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class RegisterController extends Controller
{
    public function __construct(
        private readonly AuthServiceInterface $authService,
        private readonly SeoMetadataFactoryInterface $seo,
        private readonly EmailVerificationPolicyInterface $emailVerification,
        private readonly RegistrationFieldRegistryInterface $registrationFields,
        private readonly RegistrationLegalInterface $legal,
    ) {}

    public function create(): Response
    {
        return Inertia::render('Auth/Register', [
            'seo' => $this->seo->forPage(new SeoPageDTO(
                title: (string) __('seo.titles.register'),
                noindex: true,
            ))->toArray(),
            // Module fields (core#699), without their rules; the registry never throws
            'registrationFields' => array_map(
                static fn (RegistrationFieldDTO $field): array => $field->toArray(),
                $this->registrationFields->available(),
            ),
            // The terms are accepted, the privacy policy only informs (core#1308)
            'termsAsked' => $this->legal->termsAsked(),
            'privacyNotice' => $this->legal->privacyNotice()->toArray(),
        ]);
    }

    public function store(RegisterRequest $request): RedirectResponse
    {
        /** @var array{name: string, display_name: string, email: string, password: string, registration_fields?: mixed, accept_terms?: mixed} $validated */
        $validated = $request->validated();

        $dto = CreateUserDTO::fromArray($validated);

        try {
            $this->authService->register($dto, $request->registrationFieldValues());
        } catch (TermsNotAcceptedException) {
            // Published between the check of the form and this: the page asks for them now
            throw ValidationException::withMessages(['accept_terms' => (string) __('auth.terms_not_accepted')]);
        }

        // A new account never has two-factor authentication on, so this signs it in
        $this->authService->attemptLogin($validated['email'], $validated['password']);

        $request->session()->regenerate();

        // Straight to the notice: any page asked for stays as "intended" until the email is verified
        $user = $request->user();
        if ($user !== null && $this->emailVerification->mustVerify($user)) {
            return redirect()->route('verification.notice')
                ->with('success', __('auth.registered'));
        }

        return redirect()->intended(route('home'))
            ->with('success', __('auth.registered'));
    }
}
