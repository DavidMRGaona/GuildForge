<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Mail\Resend\ResendWebhookSecret;
use Closure;
use Illuminate\Http\Request;
use Resend\Laravel\Http\Middleware\VerifyWebhookSignature;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets through only what Resend signed with the secret kept in the mail settings (core#1127). The package
 * checks signatures only when its own configuration has a secret and takes everything otherwise; without a
 * usable one the address does not exist here.
 */
final readonly class AcceptSignedResendNotices
{
    public function __construct(
        private SettingsServiceInterface $settings,
        private VerifyWebhookSignature $signature,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) $this->settings->getEncrypted(ResendWebhookSecret::SETTING, '');

        abort_unless(ResendWebhookSecret::isUsable($secret), 404);

        config(['resend.webhook.secret' => $secret]);

        return $this->signature->handle($request, $next);
    }
}
