<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Mail\Ses;

use App\Infrastructure\Mail\Ses\SnsAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SnsAddressTest extends TestCase
{
    #[DataProvider('regions')]
    public function test_it_knows_the_service_in_every_region(string $host): void
    {
        $this->assertTrue(SnsAddress::isCertificate("https://{$host}/SimpleNotificationService-7506a1e35b36ef5a444dd1a8e7cc3ed8.pem"));
        $this->assertTrue(SnsAddress::isConfirmation("https://{$host}/?Action=ConfirmSubscription&TopicArn=arn:aws:sns:eu-west-1:123456789012:mail_1&Token=2336412f37fb"));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function regions(): iterable
    {
        foreach (['us-east-1', 'eu-west-1', 'eu-south-2', 'ap-southeast-2', 'ca-central-1', 'il-central-1', 'us-gov-west-1'] as $region) {
            yield $region => ["sns.{$region}.amazonaws.com"];
        }

        yield 'cn-north-1' => ['sns.cn-north-1.amazonaws.com.cn'];
    }
}
