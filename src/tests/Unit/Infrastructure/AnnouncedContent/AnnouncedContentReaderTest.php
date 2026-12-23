<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\AnnouncedContent;

use App\Application\AnnouncedContent\Enums\AnnouncedContentStatus;
use App\Application\AnnouncedContent\Services\AnnouncedContentInterface;
use App\Application\Modules\DTOs\ModulesNotRunningDTO;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Infrastructure\AnnouncedContent\AnnouncedContentReader;
use App\Infrastructure\AnnouncedContent\AnnouncedContentSourceRegistry;
use App\Infrastructure\Support\DailyWarnings;
use App\Modules\ModuleLoader;
use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\AnnouncedContent\FakeAnnouncedContentSource;
use Tests\TestCase;

final class AnnouncedContentReaderTest extends TestCase
{
    private const string TYPE = 'forum.discussion';

    private const string URL = 'https://example.test/foro/t/7';

    private AnnouncedContentSourceRegistry $registry;

    private int $bindings = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registry = new AnnouncedContentSourceRegistry;
    }

    public function test_the_reader_is_bound_once_per_request_or_job(): void
    {
        $reader = $this->app->make(AnnouncedContentInterface::class);

        $this->assertSame($reader, $this->app->make(AnnouncedContentInterface::class));
        $this->app->forgetScopedInstances();
        $this->assertNotSame($reader, $this->app->make(AnnouncedContentInterface::class));
    }

    public function test_the_source_of_the_type_decides(): void
    {
        $this->register('forum', new FakeAnnouncedContentSource(self::TYPE, ['7']));
        $this->register('forum', new FakeAnnouncedContentSource('forum.poll', ['8']));

        $this->assertSame(AnnouncedContentStatus::Announceable, $this->reader()->statusOf(self::TYPE, '7', self::URL));
        $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->reader()->statusOf(self::TYPE, '8', self::URL));
    }

    public function test_the_source_is_told_the_address_about_to_be_sent(): void
    {
        $source = new FakeAnnouncedContentSource(self::TYPE, ['7']);
        $this->register('forum', $source);

        $this->reader()->statusOf(self::TYPE, '7', self::URL);

        $this->assertSame([self::URL], $source->urls);
    }

    public function test_the_core_may_answer_for_its_own_content(): void
    {
        $this->register(null, new FakeAnnouncedContentSource('core.thing', ['7']));

        $this->assertSame(AnnouncedContentStatus::Announceable, $this->reader()->statusOf('core.thing', '7', self::URL));
    }

    public function test_a_module_named_core_never_answers_for_the_core(): void
    {
        $this->register('core', new FakeAnnouncedContentSource('core.thing', ['7']));

        $this->assertSame(AnnouncedContentStatus::Failed, $this->reader()->statusOf('core.thing', '7', self::URL));
    }

    public function test_a_class_two_modules_register_answers_only_for_its_owner(): void
    {
        $this->app->bind('shared-source', static fn (): FakeAnnouncedContentSource => new FakeAnnouncedContentSource(self::TYPE, ['7']));
        $this->registry->register('shared-source', 'forum');
        $this->registry->register('shared-source', 'surveys');

        $this->assertSame(AnnouncedContentStatus::Announceable, $this->reader()->statusOf(self::TYPE, '7', self::URL));
        $this->assertSame(AnnouncedContentStatus::Failed, $this->reader()->statusOf('surveys.survey', '7', self::URL));
    }

    public function test_only_announceable_content_may_go_out(): void
    {
        $this->assertSame(
            [AnnouncedContentStatus::Announceable],
            array_values(array_filter(AnnouncedContentStatus::cases(), static fn (AnnouncedContentStatus $status): bool => $status->mayGoOut())),
        );
    }

    #[DataProvider('typesNobodyOffers')]
    public function test_a_type_nobody_offers_is_missing(string $type): void
    {
        $this->register('forum', new FakeAnnouncedContentSource(self::TYPE, ['7']));

        $this->assertSame(AnnouncedContentStatus::Missing, $this->reader()->statusOf($type, '7', self::URL));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function typesNobodyOffers(): iterable
    {
        yield 'a module that is not running' => ['surveys.survey'];
        yield 'another type of a running module' => ['forum.poll'];
        yield 'not a type' => ['discussion'];
        yield 'blank' => [''];
    }

    public function test_a_source_that_throws_fails_without_its_message_once_a_day(): void
    {
        $this->register('forum', new FakeAnnouncedContentSource(self::TYPE, failure: new RuntimeException('secret@example.test')));
        $log = Log::spy();
        $reader = $this->reader();

        $this->assertSame(AnnouncedContentStatus::Failed, $reader->statusOf(self::TYPE, '7', self::URL));
        $this->assertSame(AnnouncedContentStatus::Failed, $reader->statusOf(self::TYPE, '7', self::URL));
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['module'] === 'forum'
                && $context['reason'] === 'threw'
                && $context['exception'] === RuntimeException::class
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret@example.test'),
        );
    }

    /**
     * @param  Closure(): object  $build
     */
    #[DataProvider('brokenSources')]
    public function test_a_broken_source_of_the_owner_fails_instead_of_passing_for_nobody(Closure $build, string $reason): void
    {
        $this->bindSource('forum', $build);
        $log = Log::spy();

        $this->assertSame(AnnouncedContentStatus::Failed, $this->reader()->statusOf(self::TYPE, '7', self::URL));
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => $context['reason'] === $reason,
        );
    }

    /**
     * @return iterable<string, array{Closure(): object, string}>
     */
    public static function brokenSources(): iterable
    {
        yield 'does not build' => [static fn (): never => throw new RuntimeException('no database'), 'unbuildable'];
        yield 'is not a source' => [static fn (): stdClass => new stdClass, 'not_a_source'];
        yield 'has no valid type' => [static fn (): FakeAnnouncedContentSource => new FakeAnnouncedContentSource('discussion'), 'invalid_type'];
        yield 'cannot say its type' => [static fn (): FakeAnnouncedContentSource => new class extends FakeAnnouncedContentSource
        {
            public function type(): string
            {
                throw new RuntimeException('no database');
            }
        }, 'unbuildable'];
        yield 'answers something else than yes or no' => [static fn (): FakeAnnouncedContentSource => new class('forum.discussion') extends FakeAnnouncedContentSource
        {
            public function isAnnounceable(string $id, string $url): bool
            {
                /** @phpstan-ignore return.type (what a careless source could answer) */
                return 'yes';
            }
        }, 'threw'];
        yield 'answers for another module' => [static fn (): FakeAnnouncedContentSource => new FakeAnnouncedContentSource('surveys.survey'), 'invalid_type'];
    }

    public function test_a_broken_source_never_costs_another_one_of_its_module(): void
    {
        $this->bindSource('forum', static fn (): stdClass => new stdClass);
        $this->register('forum', new FakeAnnouncedContentSource(self::TYPE, ['7']));

        $this->assertSame(AnnouncedContentStatus::Announceable, $this->reader()->statusOf(self::TYPE, '7', self::URL));
    }

    public function test_a_module_never_answers_for_another(): void
    {
        $this->register('surveys', new FakeAnnouncedContentSource(self::TYPE, ['7']));

        $this->assertSame(AnnouncedContentStatus::Missing, $this->reader()->statusOf(self::TYPE, '7', self::URL));
    }

    public function test_two_sources_of_one_type_fail(): void
    {
        $this->register('forum', new FakeAnnouncedContentSource(self::TYPE, ['7']));
        $this->register('forum', new FakeAnnouncedContentSource(self::TYPE, ['7']));

        $this->assertSame(AnnouncedContentStatus::Failed, $this->reader()->statusOf(self::TYPE, '7', self::URL));
    }

    public function test_a_module_whose_hook_threw_fails(): void
    {
        $this->registry->markUnreadable('forum');

        $this->assertSame(AnnouncedContentStatus::Failed, $this->reader()->statusOf(self::TYPE, '7', self::URL));
        $this->assertSame(AnnouncedContentStatus::Missing, $this->reader()->statusOf('surveys.survey', '7', self::URL));
    }

    public function test_an_enabled_module_that_is_not_loaded_fails_and_a_disabled_one_is_missing(): void
    {
        $modules = new ModulesNotRunningDTO(inactive: ['surveys'], broken: ['forum']);

        $this->assertSame(AnnouncedContentStatus::Failed, $this->reader($modules)->statusOf(self::TYPE, '7', self::URL));
        $this->assertSame(AnnouncedContentStatus::Missing, $this->reader($modules)->statusOf('surveys.survey', '7', self::URL));
    }

    public function test_modules_that_cannot_be_read_fail(): void
    {
        $this->assertSame(
            AnnouncedContentStatus::Failed,
            $this->reader(new RuntimeException('no database'))->statusOf(self::TYPE, '7', self::URL),
        );
    }

    private function register(?string $module, FakeAnnouncedContentSource $source): void
    {
        $this->bindSource($module, static fn (): FakeAnnouncedContentSource => $source);
    }

    /**
     * @param  Closure(): object  $build
     */
    private function bindSource(?string $module, Closure $build): void
    {
        $id = 'announced-content-source-'.$this->bindings++;
        $this->app->bind($id, $build);
        $this->registry->register($id, $module);
    }

    private function reader(ModulesNotRunningDTO|RuntimeException $modules = new ModulesNotRunningDTO([], [])): AnnouncedContentReader
    {
        $inactive = $this->createStub(InactiveModulesInterface::class);
        $modules instanceof RuntimeException
            ? $inactive->method('read')->willThrowException($modules)
            : $inactive->method('read')->willReturn($modules);

        return new AnnouncedContentReader(
            $this->registry,
            $this->app,
            new DailyWarnings(AnnouncedContentReader::WARNING_PREFIX, static fn (): Repository => new Repository(new ArrayStore)),
            $inactive,
            $this->app->make(ModuleLoader::class),
        );
    }
}
