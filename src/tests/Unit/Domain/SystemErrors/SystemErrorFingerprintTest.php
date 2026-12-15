<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\SystemErrors;

use App\Domain\SystemErrors\SystemErrorRules;
use App\Domain\SystemErrors\ValueObjects\SystemErrorFingerprint;
use PHPUnit\Framework\TestCase;

final class SystemErrorFingerprintTest extends TestCase
{
    public function test_class_file_and_line_make_the_fingerprint(): void
    {
        $one = new SystemErrorFingerprint('RuntimeException', 'app/One.php', 10, 'core');

        $this->assertSame(64, strlen($one->hash()));
        $this->assertSame($one->hash(), (new SystemErrorFingerprint('RuntimeException', 'app/One.php', 10, 'forum'))->hash());
        $this->assertNotSame($one->hash(), (new SystemErrorFingerprint('LogicException', 'app/One.php', 10, 'core'))->hash());
        $this->assertNotSame($one->hash(), (new SystemErrorFingerprint('RuntimeException', 'app/Two.php', 10, 'core'))->hash());
        $this->assertNotSame($one->hash(), (new SystemErrorFingerprint('RuntimeException', 'app/One.php', 11, 'core'))->hash());
    }

    public function test_long_values_are_cut_to_their_columns_keeping_the_end_of_the_path(): void
    {
        $file = str_repeat('a/', 200).'Last.php';
        $fingerprint = new SystemErrorFingerprint(str_repeat('C', 300), $file, -1, '');

        $this->assertSame(SystemErrorRules::MAX_CLASS_LENGTH, mb_strlen($fingerprint->exceptionClass));
        $this->assertSame(SystemErrorRules::MAX_FILE_LENGTH, mb_strlen($fingerprint->file));
        $this->assertStringEndsWith('Last.php', $fingerprint->file);
        $this->assertSame(0, $fingerprint->line);
        $this->assertSame(SystemErrorRules::CORE_MODULE, $fingerprint->module);
    }
}
