<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Impersonation;

use App\Infrastructure\Impersonation\ImpersonatedName;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class ImpersonatedNameTest extends TestCase
{
    #[TestWith(['Ana', 'Ana'])]
    #[TestWith([null, 'cuenta-de-ana'])]
    #[TestWith(['  ', 'cuenta-de-ana'])]
    #[TestWith(["\u{00A0}", 'cuenta-de-ana'])]
    public function test_an_account_without_a_public_name_goes_by_its_account_name(?string $publicName, string $shown): void
    {
        $account = (new UserModel)->forceFill(['name' => 'cuenta-de-ana', 'display_name' => $publicName]);

        $this->assertSame($shown, ImpersonatedName::of($account));
    }

    public function test_nobody_has_no_name(): void
    {
        $this->assertSame('', ImpersonatedName::of(null));
    }
}
