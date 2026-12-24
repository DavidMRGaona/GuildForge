<?php

declare(strict_types=1);

namespace App\Application\Legal\Contracts;

/**
 * Nothing in every part: a module overrides only what it says.
 */
abstract class AbstractPrivacyPolicyPieces implements PrivacyPolicyPiecesInterface
{
    public function uses(): array
    {
        return [];
    }

    public function categories(): array
    {
        return [];
    }

    public function retention(): array
    {
        return [];
    }

    public function recipients(): array
    {
        return [];
    }

    public function transfers(): array
    {
        return [];
    }

    public function leaving(): array
    {
        return [];
    }

    public function listItems(): array
    {
        return [];
    }
}
