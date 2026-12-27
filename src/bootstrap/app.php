<?php

declare(strict_types=1);

use App\Application\SystemErrors\Services\SystemErrorRecorderInterface;
use App\Domain\Media\Exceptions\UploadedImageRefusedException;
use App\Http\Middleware\AllowCameraOnThisPage;
use App\Http\Middleware\ApplyImpersonation;
use App\Http\Middleware\BlockBotsMiddleware;
use App\Http\Middleware\BlockSiteWritesWhenImpersonatingReadOnly;
use App\Http\Middleware\EnsureEmailIsVerifiedWhenRequired;
use App\Http\Middleware\EnsureLoginIsEnabled;
use App\Http\Middleware\EnsurePublicNameIsChosen;
use App\Http\Middleware\EnsureRegistrationIsEnabled;
use App\Http\Middleware\EnsureSessionPassedTwoFactor;
use App\Http\Middleware\EnsureSiteIsNotInMaintenance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepOutOfSearchEngines;
use App\Http\Middleware\RecordAccountUse;
use App\Http\Middleware\SecurityHeadersMiddleware;
use App\Infrastructure\Database\DiscreetPostgresConnection;
use App\Infrastructure\Time\StorageTimezoneResolver;
use App\Providers\ModulesServiceProvider;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Livewire\Exceptions\MaxNestingDepthExceededException;
use Livewire\Exceptions\PayloadTooLargeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withProviders([
        ModulesServiceProvider::class,
    ])
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: StorageTimezoneResolver::HEALTH_PATH,
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(
            at: env('TRUSTED_PROXIES', '*'),
            headers: Request::HEADER_X_FORWARDED_FOR |
                     Request::HEADER_X_FORWARDED_HOST |
                     Request::HEADER_X_FORWARDED_PORT |
                     Request::HEADER_X_FORWARDED_PROTO |
                     Request::HEADER_X_FORWARDED_AWS_ELB
        );

        // Prepended, so it wraps the whole group: its headers reach every answer, also those given
        // before the controllers run (CSRF 419, guest redirects, the two-factor check's 503 and
        // sign-out redirect, the impersonation's refusals). Appended, the middleware priority would
        // still put StartSession, CSRF, Authenticate and SubstituteBindings ahead of it
        $middleware->web(append: [
            // Before the impersonation applies: the seal checked is the session owner's, and a session
            // without it ends the impersonation outside the safety net, so its log entry is closed
            // (core#768)
            EnsureSessionPassedTwoFactor::class,
            // Then: everything after it (shared props, maintenance, verification, the
            // controllers) sees the impersonated account. Livewire requests are web requests.
            ApplyImpersonation::class,
            // «Solo mirar»: the site only reads (core#574); needs the context ApplyImpersonation fills
            BlockSiteWritesWhenImpersonatingReadOnly::class,
            // Once the session is known to be good and whose it really is (core#1060)
            RecordAccountUse::class,
            HandleInertiaRequests::class,
            EnsureSiteIsNotInMaintenance::class,
            EnsureEmailIsVerifiedWhenRequired::class,
            // After the email: an account that must verify it can still correct it (core#855)
            EnsurePublicNameIsChosen::class,
        ],
            prepend: [
                SecurityHeadersMiddleware::class,
            ]);

        // The priority moves `auth` ahead of a route's own middleware, so its redirect to sign in (and
        // the web group's, such as the one to verify the email) left before the robots header was set.
        // Ahead of it, the header reaches every answer of the routes that list it (core#1046); it only
        // sets a header after the rest ran, so wrapping more changes nothing else
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: KeepOutOfSearchEngines::class,
        );

        // Bot protection - runs on ALL requests
        $middleware->append(BlockBotsMiddleware::class);

        $middleware->alias([
            'registration.enabled' => EnsureRegistrationIsEnabled::class,
            'login.enabled' => EnsureLoginIsEnabled::class,
            'bot-protection' => BlockBotsMiddleware::class,
            AllowCameraOnThisPage::ALIAS => AllowCameraOnThisPage::class,
            EnsureEmailIsVerifiedWhenRequired::ALIAS => EnsureEmailIsVerifiedWhenRequired::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A wrong password sends the form back with its input flashed to the session: a code (also a
        // valid recovery code) typed next to it must not be kept there (two-factor, core#769)
        $exceptions->dontFlash(['code']);

        // An uploaded image only storing it found out it could not be stored (core#1096): the form is told on the
        // field that sent it. Without an uploaded file (a command, a queued job) it stays the error it is
        $exceptions->map(UploadedImageRefusedException::class, static function (UploadedImageRefusedException $refusal): Throwable {
            $field = array_key_first(request()->allFiles());

            return $field === null ? $refusal : ValidationException::withMessages([$field => $refusal->userMessage()]);
        });

        // A text with more levels than a panel request may carry (lists within lists, core#1349) is
        // something to change in the text, not an error of the site: the panel explains it by this
        // status (AdminPanelProvider) and the page keeps what was written
        $exceptions->map(
            MaxNestingDepthExceededException::class,
            static fn (MaxNestingDepthExceededException $exception): Throwable => new UnprocessableEntityHttpException('Too many nested levels.', $exception),
        );

        // Livewire's limit of size (`livewire.payload.max_size`), the same way (core#1351)
        $exceptions->map(
            PayloadTooLargeException::class,
            static fn (PayloadTooLargeException $exception): Throwable => new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'The page is too large.', $exception),
        );

        // Server errors grouped by fingerprint, for the panel's «Errores» page and its notices
        // (core#955). Only what the handler logs gets here (no validation, 404, 403...); the log line
        // is written all the same, and the recorder never throws
        $exceptions->report(static function (Throwable $exception): void {
            try {
                app(SystemErrorRecorderInterface::class)->reported($exception);
            } catch (Throwable) {
                // An exception before the providers registered: the log keeps it
            }
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

// Before any provider registers (framework, package or app), so no date is created before the
// storage zone is known. The marker lives in the database, so its provider comes first.
$app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
    DiscreetPostgresConnection::register();
    $app->register(DatabaseServiceProvider::class);

    (new StorageTimezoneResolver)->apply($app);
});

return $app;
