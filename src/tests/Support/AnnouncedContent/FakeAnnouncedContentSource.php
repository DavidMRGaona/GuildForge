<?php

declare(strict_types=1);

namespace Tests\Support\AnnouncedContent;

use App\Application\AnnouncedContent\Contracts\AnnouncedContentSourceInterface;
use Throwable;

/**
 * An announced content source for tests (core#1169): the ids it holds can be announced, any other
 * cannot, or it throws the failure it was given. Register it by a container id bound to it to stand
 * for another module's source with the real reader.
 */
class FakeAnnouncedContentSource implements AnnouncedContentSourceInterface
{
    /** @var list<string> the addresses it was asked about */
    public array $urls = [];

    /**
     * @param  list<string>  $announceable
     */
    public function __construct(
        private readonly string $type = 'example-module.thing',
        private array $announceable = [],
        public ?Throwable $failure = null,
    ) {}

    public function add(string $id): void
    {
        $this->announceable[] = $id;
    }

    public function withdraw(string $id): void
    {
        $this->announceable = array_values(array_diff($this->announceable, [$id]));
    }

    public function type(): string
    {
        return $this->type;
    }

    public function isAnnounceable(string $id, string $url): bool
    {
        $this->urls[] = $url;

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return in_array($id, $this->announceable, true);
    }
}
