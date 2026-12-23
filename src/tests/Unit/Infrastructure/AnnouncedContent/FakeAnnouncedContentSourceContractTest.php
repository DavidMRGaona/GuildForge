<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\AnnouncedContent;

use App\Application\AnnouncedContent\Contracts\AnnouncedContentSourceInterface;
use App\Application\AnnouncedContent\Enums\AnnouncedContentStatus;
use App\Application\AnnouncedContent\Services\AnnouncedContentSourceRegistryInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\AnnouncedContent\AnnouncedContentSourceContractTests;
use Tests\Support\AnnouncedContent\FakeAnnouncedContent;
use Tests\Support\AnnouncedContent\FakeAnnouncedContentSource;
use Tests\TestCase;

/** The contract checks module sources run, against a source that keeps it */
final class FakeAnnouncedContentSourceContractTest extends TestCase
{
    use AnnouncedContentSourceContractTests;
    use LazilyRefreshDatabase;

    private const string URL = 'https://example.test/x';

    private FakeAnnouncedContentSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = new FakeAnnouncedContentSource;
        $this->app->instance(FakeAnnouncedContentSource::class, $this->source);
        $this->app->make(AnnouncedContentSourceRegistryInterface::class)->register(FakeAnnouncedContentSource::class, 'example-module');
    }

    public function test_the_double_for_senders_answers_what_it_was_told_and_nobody_answers_for_the_rest(): void
    {
        $content = new FakeAnnouncedContent;
        $content->set('forum.discussion', '7', AnnouncedContentStatus::Failed);

        $this->assertSame(AnnouncedContentStatus::Failed, $content->statusOf('forum.discussion', '7', self::URL));
        $this->assertSame(AnnouncedContentStatus::Missing, $content->statusOf('forum.discussion', '8', self::URL));
        $this->assertSame([['forum.discussion', '7', self::URL], ['forum.discussion', '8', self::URL]], $content->asked);
    }

    protected function announcedContentSource(): AnnouncedContentSourceInterface
    {
        return $this->source;
    }

    protected function announcedContentSourceOwner(): string
    {
        return 'example-module';
    }

    protected function createAnnounceableContent(): string
    {
        $id = (string) Str::uuid7();
        $this->source->add($id);

        return $id;
    }

    protected function announcedContentUrl(string $id): string
    {
        return self::URL;
    }

    protected function withdrawAnnounceableContent(string $id): void
    {
        $this->source->withdraw($id);
    }
}
