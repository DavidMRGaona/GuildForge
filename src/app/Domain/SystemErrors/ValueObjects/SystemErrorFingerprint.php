<?php

declare(strict_types=1);

namespace App\Domain\SystemErrors\ValueObjects;

use App\Domain\SystemErrors\SystemErrorRules;

/**
 * What groups occurrences of one server error (core#955): the exception's class and the first file
 * and line of the site's own code (core or module) it went through. When it was thrown outside that
 * code (a `vendor` file), that origin counts too: otherwise every error raised in a library would
 * share the frame of the innermost middleware or of the entry script. Never the message, which may
 * hold personal data, SQL with its values or tokens.
 */
final readonly class SystemErrorFingerprint
{
    private const string ANONYMOUS = '@anonymous';

    public string $exceptionClass;

    public string $file;

    public int $line;

    public string $module;

    public ?string $originFile;

    public ?int $originLine;

    /**
     * @param  string  $file  Relative to the application's root
     * @param  string|null  $originFile  Where it was thrown when that is not $file, relative to the root
     */
    public function __construct(string $exceptionClass, string $file, int $line, string $module, ?string $originFile = null, ?int $originLine = null)
    {
        $this->exceptionClass = mb_substr($this->className($exceptionClass), 0, SystemErrorRules::MAX_CLASS_LENGTH);
        $this->file = $this->path($file);
        $this->line = max(0, $line);
        $this->module = mb_substr($module === '' ? SystemErrorRules::CORE_MODULE : $module, 0, SystemErrorRules::MAX_MODULE_LENGTH);
        $origin = $originFile === null ? null : $this->path($originFile);
        $this->originFile = $origin === '' ? null : $origin;
        $this->originLine = $this->originFile === null ? null : max(0, (int) $originLine);
    }

    /** 64 hexadecimal characters; the module follows from the file, so it is left out */
    public function hash(): string
    {
        $parts = [$this->exceptionClass, $this->file, (string) $this->line];
        if ($this->originFile !== null) {
            $parts[] = $this->originFile;
            $parts[] = (string) $this->originLine;
        }

        return hash('sha256', implode("\n", $parts));
    }

    /**
     * An anonymous class is named «Parent@anonymous», then a NUL byte and the absolute path where it
     * was declared: only the first part is kept
     */
    private function className(string $class): string
    {
        $anonymous = strpos($class, self::ANONYMOUS);
        if ($anonymous !== false) {
            $class = substr($class, 0, $anonymous + strlen(self::ANONYMOUS));
        }

        return $this->printable($class);
    }

    /** The end of a long path says more than its start */
    private function path(string $path): string
    {
        $path = $this->printable($path);

        return mb_strlen($path) > SystemErrorRules::MAX_FILE_LENGTH
            ? mb_substr($path, -SystemErrorRules::MAX_FILE_LENGTH)
            : $path;
    }

    private function printable(string $value): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]/', '', $value);
    }
}
