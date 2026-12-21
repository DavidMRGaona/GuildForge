<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRules;
use App\Infrastructure\PrivateFiles\PrivateFileKindDetector;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use InvalidArgumentException;
use SplFileInfo;

/**
 * A file the private store would take (core#1015): one of the kinds, read from its bytes, and no larger
 * than the maximum. For forms, so the field says what is wrong before saving; the store checks again.
 */
final readonly class AcceptedPrivateFile implements ValidationRule
{
    /**
     * @param  list<PrivateFileKind>  $kinds
     */
    public function __construct(
        private array $kinds,
        private int $maxBytes = PrivateFileRules::MAX_BYTES,
    ) {
        if ($kinds === [] || $maxBytes < 1 || $maxBytes > PrivateFileRules::MAX_BYTES) {
            throw new InvalidArgumentException('Invalid kinds or maximum size of a private file.');
        }
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $path = $value instanceof SplFileInfo ? $value->getRealPath() : false;
        $size = is_string($path) && is_file($path) ? filesize($path) : false;

        if ($size === false || $size === 0) {
            $fail(__('validation.private_file_unreadable'));

            return;
        }

        if ($size > $this->maxBytes) {
            $fail(__('validation.private_file_size', ['size' => PrivateFileRefusedException::megabytes($this->maxBytes)]));

            return;
        }

        if (! (new PrivateFileKindDetector)->detect($path, $this->kinds) instanceof PrivateFileKind) {
            $fail(__('validation.private_file_kind', ['kinds' => implode(', ', PrivateFileKind::labels($this->kinds))]));
        }
    }
}
