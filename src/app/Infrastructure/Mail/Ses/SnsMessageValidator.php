<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Ses;

use Illuminate\Support\Facades\Http;

final readonly class SnsMessageValidator implements SnsMessageValidatorInterface
{
    private const array REQUIRED_FIELDS = ['Type', 'SignatureVersion', 'Signature', 'SigningCertURL'];

    private const array NOTIFICATION_SIGNING_FIELDS = ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'];

    private const array SUBSCRIPTION_SIGNING_FIELDS = ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];

    /**
     * @param  array<string, mixed>  $message
     */
    public function isValid(array $message): bool
    {
        if (! $this->hasRequiredFields($message)) {
            return false;
        }

        if ($message['SignatureVersion'] !== '1') {
            return false;
        }

        if (! $this->comesFromExpectedTopic($message) || ! $this->hasOnlyTextToSign($message)) {
            return false;
        }

        if (! SnsAddress::isCertificate($message['SigningCertURL'])) {
            return false;
        }

        return $this->verifySignature($message);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function hasRequiredFields(array $message): bool
    {
        return array_all(self::REQUIRED_FIELDS, fn ($field) => isset($message[$field]) && is_string($message[$field]));
    }

    /**
     * The service signs the notices of every account alike, so a site that names its topic takes no other.
     *
     * @param  array<string, mixed>  $message
     */
    private function comesFromExpectedTopic(array $message): bool
    {
        $expected = config('services.ses.sns_topic_arn');

        return ! is_string($expected) || $expected === '' || ($message['TopicArn'] ?? null) === $expected;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function hasOnlyTextToSign(array $message): bool
    {
        return array_all(
            [...self::NOTIFICATION_SIGNING_FIELDS, ...self::SUBSCRIPTION_SIGNING_FIELDS],
            static fn (string $field): bool => ! isset($message[$field]) || is_string($message[$field]),
        );
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function verifySignature(array $message): bool
    {
        $certPem = $this->fetchCertificate($message['SigningCertURL']);

        if ($certPem === null) {
            return false;
        }

        $publicKey = openssl_pkey_get_public($certPem);

        if ($publicKey === false) {
            return false;
        }

        $signingString = $this->buildSigningString($message);
        $signature = base64_decode($message['Signature'], true);

        if ($signature === false) {
            return false;
        }

        return openssl_verify($signingString, $signature, $publicKey, OPENSSL_ALGO_SHA1) === 1;
    }

    private function fetchCertificate(string $url): ?string
    {
        $response = Http::timeout(5)->withoutRedirecting()->get($url)
            // The service tries again after an error of ours, but not after a refusal
            ->throwIfServerError();

        if (! $response->successful()) {
            return null;
        }

        return $response->body();
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function buildSigningString(array $message): string
    {
        $type = $message['Type'] ?? '';

        $fields = $type === 'Notification'
            ? self::NOTIFICATION_SIGNING_FIELDS
            : self::SUBSCRIPTION_SIGNING_FIELDS;

        $pairs = '';

        foreach ($fields as $field) {
            if (isset($message[$field])) {
                $pairs .= $field."\n".$message[$field]."\n";
            }
        }

        return $pairs;
    }
}
