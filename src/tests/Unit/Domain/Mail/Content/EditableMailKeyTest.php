<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Mail\Content;

use App\Domain\Mail\Content\ValueObjects\EditableMailKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EditableMailKeyTest extends TestCase
{
    public function test_a_key_follows_site_block_rules(): void
    {
        $key = EditableMailKey::tryFrom('core.welcome');

        $this->assertInstanceOf(EditableMailKey::class, $key);
        $this->assertSame('core.welcome', $key->value);
        $this->assertSame('core', $key->owner());
        $this->assertSame('memberships', EditableMailKey::tryFrom('memberships.membership_expiring')?->owner());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidKeys(): array
    {
        return [
            'capital letters' => ['Core.welcome'],
            'no owner' => ['welcome'],
            'empty' => [''],
            'trailing dot' => ['core.'],
            'spaces' => ['core. welcome'],
        ];
    }

    #[DataProvider('invalidKeys')]
    public function test_other_keys_are_refused(string $key): void
    {
        $this->assertNull(EditableMailKey::tryFrom($key));
    }
}
