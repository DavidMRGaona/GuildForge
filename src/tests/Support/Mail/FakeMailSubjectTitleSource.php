<?php

declare(strict_types=1);

namespace Tests\Support\Mail;

use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A title source (core#1229) that answers as the test says: with the titles it was given, each for
 * one account or for everybody, or with whatever a closure returns.
 */
class FakeMailSubjectTitleSource implements MailSubjectTitleSourceInterface
{
    /** @var array<string, array{string, ?string}> id => title and the only account that reads it */
    private array $titles = [];

    /** @var list<list<string>> The ids of each call */
    public array $asked = [];

    /**
     * @param  (Closure(list<string>, Authenticatable): array<array-key, mixed>)|null  $answer
     */
    public function __construct(
        private readonly string $type = 'example-module.thing',
        private readonly ?Closure $answer = null,
    ) {}

    public function set(string $id, string $title, ?UserModel $onlyFor = null): void
    {
        $this->titles[$id] = [$title, $onlyFor?->id];
    }

    public function type(): string
    {
        return $this->type;
    }

    public function titles(array $ids, Authenticatable $account): array
    {
        $this->asked[] = $ids;

        if ($this->answer instanceof Closure) {
            return ($this->answer)($ids, $account);
        }

        $titles = [];

        foreach ($ids as $id) {
            [$title, $onlyFor] = $this->titles[$id] ?? [null, null];

            if ($title !== null && ($onlyFor === null || $onlyFor === $account->getAuthIdentifier())) {
                $titles[$id] = $title;
            }
        }

        return $titles;
    }
}
