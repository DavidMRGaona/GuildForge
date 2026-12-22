<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Resend;

use GuzzleHttp\Client as HttpClient;
use Resend\Client;
use Resend\Laravel\Exceptions\ApiKeyIsMissing;
use Resend\Transporters\HttpTransporter;
use Resend\ValueObjects\ApiKey;
use Resend\ValueObjects\Transporter\BaseUri;
use Resend\ValueObjects\Transporter\Headers;

/**
 * The package's client, but one that gives up when Resend does not answer (core#1130): its own waits for
 * ever, and a worker cannot stop a request under way, so the whole queue would wait with it.
 */
final class ResendClient
{
    public static function make(): Client
    {
        $key = config('resend.api_key') ?? config('services.resend.key');

        if (! is_string($key)) {
            throw ApiKeyIsMissing::create();
        }

        return new Client(new HttpTransporter(
            new HttpClient([
                'timeout' => config()->integer('resend.timeout'),
                'connect_timeout' => min(10, config()->integer('resend.timeout')),
            ]),
            BaseUri::from(getenv('RESEND_BASE_URL') ?: 'api.resend.com'),
            Headers::withAuthorization(ApiKey::from($key)),
        ));
    }
}
