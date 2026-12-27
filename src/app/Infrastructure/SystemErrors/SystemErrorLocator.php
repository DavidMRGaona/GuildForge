<?php

declare(strict_types=1);

namespace App\Infrastructure\SystemErrors;

use App\Domain\SystemErrors\SystemErrorRules;
use App\Domain\SystemErrors\ValueObjects\SystemErrorFingerprint;
use App\Infrastructure\Database\DiscreetPostgresConnection;
use App\Infrastructure\Filament\KeepTablesOnAPageWithRows;
use App\Infrastructure\Mail\Failures\FailureNotingMailer;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use ReflectionClass;
use Throwable;

/**
 * Builds the fingerprint of an exception (core#955): its class, the first file and line of the site's
 * own code it went through (the core or a module, never a `vendor` directory) and, when it was thrown
 * elsewhere, the file and line where it was thrown. The file of a module gives the module's name. Only
 * file names and lines are read from the trace: never its arguments.
 */
final readonly class SystemErrorLocator
{
    /**
     * Own code that only wraps the library's (core#1291), by the method it calls: in the trace of every
     * query, every mail and every list of the panel, it would make a single error of all of them.
     *
     * @var array<class-string, string>
     */
    private const array WRAPPERS = [
        DiscreetPostgresConnection::class => 'run',
        FailureNotingMailer::class => 'send',
        KeepTablesOnAPageWithRows::class => 'getTableRecords',
    ];

    public function __construct(
        private Application $app,
        private Config $config,
    ) {}

    public function locate(Throwable $exception): SystemErrorFingerprint
    {
        $root = $this->directory($this->app->basePath());
        $modules = $this->directory((string) $this->config->get('modules.path', $this->app->basePath('modules')));

        $thrownFile = $exception->getFile();
        $thrownLine = $exception->getLine();
        [$file, $line] = $this->firstOwnFrame($exception, $root) ?? [$thrownFile, $thrownLine];
        // Thrown outside the site's own code: where, so two library errors seen from the same frame differ
        $fromElsewhere = $file !== $thrownFile || $line !== $thrownLine;

        return new SystemErrorFingerprint(
            $exception::class,
            $this->relative($file, $root),
            $line,
            $this->module($file, $modules),
            $fromElsewhere ? $this->relative($thrownFile, $root) : null,
            $fromElsewhere ? $thrownLine : null,
        );
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private function firstOwnFrame(Throwable $exception, string $root): ?array
    {
        $frames = [['file' => $exception->getFile(), 'line' => $exception->getLine()], ...$exception->getTrace()];

        foreach ($frames as $frame) {
            $file = $frame['file'] ?? null;
            if (is_string($file) && $this->isOwnCode($file, $root) && ! $this->isWrapper($file, $frame['function'] ?? null)) {
                return [$file, (int) ($frame['line'] ?? 0)];
            }
        }

        return null;
    }

    private function isOwnCode(string $file, string $root): bool
    {
        if (! str_starts_with($file, $root)) {
            return false;
        }

        $relative = '/'.substr($file, strlen($root));

        return ! str_contains($relative, '/vendor/') && ! str_contains($relative, '/node_modules/');
    }

    private function isWrapper(string $file, ?string $function): bool
    {
        return array_any(
            self::WRAPPERS,
            static fn (string $wrapped, string $class): bool => $wrapped === $function && new ReflectionClass($class)->getFileName() === $file,
        );
    }

    private function module(string $file, string $modules): string
    {
        if (! str_starts_with($file, $modules)) {
            return SystemErrorRules::CORE_MODULE;
        }

        $name = strstr(substr($file, strlen($modules)), '/', true);

        return is_string($name) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $name) === 1
            ? $name
            : SystemErrorRules::CORE_MODULE;
    }

    /** Relative to the root, so no server path is kept; anything outside it keeps only its name */
    private function relative(string $file, string $root): string
    {
        return str_starts_with($file, $root) ? substr($file, strlen($root)) : basename($file);
    }

    private function directory(string $path): string
    {
        return rtrim($path, '/').'/';
    }
}
