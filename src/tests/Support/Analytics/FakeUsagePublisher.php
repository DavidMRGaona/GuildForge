<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use App\Application\Analytics\DTOs\UsageActorDTO;
use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\Services\UsageEventCatalogInterface;
use App\Application\Analytics\Services\UsagePublisherInterface;
use App\Domain\Analytics\ValueObjects\UsageEventName;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

/**
 * A usage publisher for tests (core#943): keeps what would leave instead of queueing it, with the
 * real catalogue's rules (an undeclared event is kept apart, undeclared properties are dropped)
 * and after the commit like the real one. Installed by InteractsWithUsageEvents::fakeUsageEvents().
 */
final class FakeUsagePublisher implements UsagePublisherInterface
{
    /** @var list<array{name: string, properties: array<string, string|bool>, actor: ?UsageActorDTO}> */
    private array $recorded = [];

    /** @var list<string> */
    private array $undeclared = [];

    public function __construct(
        private readonly UsageEventCatalogInterface $catalog,
    ) {}

    public function record(string $name, array $properties = [], ?UsageActorDTO $actor = null): void
    {
        $definition = $this->catalog->find($name);
        if (! $definition instanceof UsageEventDefinitionDTO || ! $definition->source->allowsServer() || ! UsageEventName::tryFrom($name) instanceof UsageEventName) {
            $this->undeclared[] = $name;

            return;
        }

        $clean = $this->catalog->clean($definition, $properties);

        DB::afterCommit(function () use ($name, $clean, $actor): void {
            $this->recorded[] = ['name' => $name, 'properties' => $clean, 'actor' => $actor];
        });
    }

    public function currentActor(): UsageActorDTO
    {
        return UsageActorDTO::system();
    }

    /**
     * @param  array<string, string|bool>|null  $properties  exactly these, once cleaned; null: any
     */
    public function assertRecorded(string $name, ?array $properties = null, int $times = 1): void
    {
        $matching = array_filter(
            $this->recorded,
            static fn (array $event): bool => $event['name'] === $name && ($properties === null || $event['properties'] === $properties),
        );

        Assert::assertCount($times, $matching, sprintf(
            'Expected the usage event [%s] %d time(s)%s; recorded: %s.',
            $name,
            $times,
            $properties === null ? '' : ' with '.json_encode($properties),
            json_encode(array_map(static fn (array $event): array => [$event['name'] => $event['properties']], $this->recorded)),
        ));
    }

    public function assertNotRecorded(string $name): void
    {
        $this->assertRecorded($name, null, 0);
    }

    public function assertNothingRecorded(): void
    {
        Assert::assertSame([], $this->recorded, 'Expected no usage event.');
    }

    /**
     * Every event recorded that the catalogue does not declare for the server: none should be.
     */
    public function assertNothingUndeclared(): void
    {
        Assert::assertSame([], $this->undeclared, 'Usage events recorded without a declaration: '.implode(', ', $this->undeclared));
    }

    /**
     * @return list<array{name: string, properties: array<string, string|bool>, actor: ?UsageActorDTO}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }
}
