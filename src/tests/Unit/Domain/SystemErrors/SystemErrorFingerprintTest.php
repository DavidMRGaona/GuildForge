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

    public function test_where_it_was_thrown_outside_own_code_tells_library_errors_apart(): void
    {
        $plain = new SystemErrorFingerprint('TypeError', 'app/Http/Middleware/Last.php', 30, 'core');
        $one = new SystemErrorFingerprint('TypeError', 'app/Http/Middleware/Last.php', 30, 'core', 'vendor/acme/a/A.php', 5);
        $other = new SystemErrorFingerprint('TypeError', 'app/Http/Middleware/Last.php', 30, 'core', 'vendor/acme/b/B.php', 9);

        $this->assertNotSame($plain->hash(), $one->hash());
        $this->assertNotSame($one->hash(), $other->hash());
        $this->assertSame('vendor/acme/a/A.php', $one->originFile);
        $this->assertSame(5, $one->originLine);
        $this->assertNull($plain->originFile);
        $this->assertNull($plain->originLine);
    }

    public function test_an_anonymous_class_keeps_neither_its_path_nor_control_characters(): void
    {
        $class = (new class extends \RuntimeException {})::class;
        $fingerprint = new SystemErrorFingerprint($class, "app/One.php\0", 1, 'core');

        $this->assertSame('RuntimeException@anonymous', $fingerprint->exceptionClass);
        $this->assertSame('app/One.php', $fingerprint->file);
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
