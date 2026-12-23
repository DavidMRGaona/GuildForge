<?php

declare(strict_types=1);

namespace Tests\Support\Activity;

use App\Application\Activity\DTOs\ActivitySubjectDTO;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * An activity source (`example-module.thing`) that describes its subjects as the test says.
 */
final class DescribingActivitySource extends FakeActivitySource
{
    /**
     * @param  Closure(list<string>, ?Authenticatable): array<string, ActivitySubjectDTO>  $describe
     */
    public function __construct(private readonly Closure $describe) {}

    public function describe(array $subjectIds, ?Authenticatable $viewer): array
    {
        return ($this->describe)($subjectIds, $viewer);
    }

    /**
     * @return array<string, ActivitySubjectDTO>
     */
    public static function titled(string $id, string $title): array
    {
        return [$id => new ActivitySubjectDTO($id, $title)];
    }
}
