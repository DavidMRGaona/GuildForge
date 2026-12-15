<?php

declare(strict_types=1);

namespace App\Domain\SystemErrors\ValueObjects;

use App\Domain\SystemErrors\SystemErrorRules;

/**
 * What groups occurrences of one server error (core#955): the exception's class and the first file
 * and line of the site's own code (core or module) it went through. Never the message, which may hold
 * personal data, SQL with its values or tokens.
 */
final readonly class SystemErrorFingerprint
{
    public string $exceptionClass;

    public string $file;

    public int $line;

    public string $module;

    /**
     * @param  string  $file  Relative to the application's root
     */
    public function __construct(string $exceptionClass, string $file, int $line, string $module)
    {
        $this->exceptionClass = mb_substr($exceptionClass, 0, SystemErrorRules::MAX_CLASS_LENGTH);
        // The end of a long path says more than its start
        $this->file = mb_strlen($file) > SystemErrorRules::MAX_FILE_LENGTH
            ? mb_substr($file, -SystemErrorRules::MAX_FILE_LENGTH)
            : $file;
        $this->line = max(0, $line);
        $this->module = mb_substr($module === '' ? SystemErrorRules::CORE_MODULE : $module, 0, SystemErrorRules::MAX_MODULE_LENGTH);
    }

    /** 64 hexadecimal characters; the module follows from the file, so it is left out */
    public function hash(): string
    {
        return hash('sha256', $this->exceptionClass."\n".$this->file."\n".$this->line);
    }
}
