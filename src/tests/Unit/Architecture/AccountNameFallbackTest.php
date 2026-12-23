<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * An account without a public name goes by its account name only through PublicName::orAccountName()
 * (core#1232): `??` and `?:` take a name of nothing but blanks for a name.
 */
final class AccountNameFallbackTest extends TestCase
{
    public function test_no_code_falls_back_to_the_account_name_by_hand(): void
    {
        $app = dirname(__DIR__, 3).'/app';
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            foreach (file($file->getPathname()) ?: [] as $number => $line) {
                // Roles have a display_name of their own, always written by the administration
                if (preg_match('/->display_name\s*(\?\?|\?:)\s*\(?\$[\w>?-]+->name\b/', $line) === 1 && ! str_contains($line, '$role->display_name')) {
                    $found[] = str_replace($app.'/', '', $file->getPathname()).':'.($number + 1);
                }
            }
        }

        $this->assertSame([], $found, 'Name the account with PublicName::orAccountName().');
    }
}
