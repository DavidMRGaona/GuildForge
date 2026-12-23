<?php

declare(strict_types=1);

namespace Tests\Support\AnnouncedContent;

use App\Application\AnnouncedContent\Contracts\AnnouncedContentSourceInterface;
use App\Application\AnnouncedContent\Enums\AnnouncedContentStatus;
use App\Application\AnnouncedContent\Services\AnnouncedContentInterface;
use App\Domain\AnnouncedContent\ValueObjects\AnnouncedContentType;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Str;

/**
 * What every announced content source must do (core#1169). Extend AnnouncedContentSourceTestCase,
 * which enables the module before each test, and say how to build the source and what it announces:
 *
 *     final class DiscussionAnnouncedContentSourceTest extends AnnouncedContentSourceTestCase
 *     {
 *         protected ?string $moduleName = 'forum';
 *
 *         protected function announcedContentSource(): AnnouncedContentSourceInterface
 *         {
 *             return $this->app->make(DiscussionAnnouncedContentSource::class);
 *         }
 *
 *         protected function createAnnounceableContent(): string
 *         {
 *             return $this->publicDiscussion()->id;
 *         }
 *
 *         protected function announcedContentUrl(string $id): string
 *         {
 *             return $this->urlOf($id);
 *         }
 *
 *         protected function withdrawAnnounceableContent(string $id): void
 *         {
 *             $this->hide($id);
 *         }
 *     }
 *
 * The test methods start with `test_announced_content` so they never clash with the class's own.
 * What they cannot check: every way the content can stop being announceable, which the module tests.
 */
trait AnnouncedContentSourceContractTests
{
    /** The source under test, built from the container as the core builds it */
    abstract protected function announcedContentSource(): AnnouncedContentSourceInterface;

    /** The module that registers the source */
    abstract protected function announcedContentSourceOwner(): string;

    /** Creates something the module announces; returns the id its event carries */
    abstract protected function createAnnounceableContent(): string;

    /** The address the announcement of it carries */
    abstract protected function announcedContentUrl(string $id): string;

    /** Hides, closes or withdraws it as people do, without deleting it if the module can */
    abstract protected function withdrawAnnounceableContent(string $id): void;

    public function test_announced_content_source_type_belongs_to_its_owner(): void
    {
        $type = AnnouncedContentType::tryFrom($this->announcedContentSource()->type());

        $this->assertInstanceOf(AnnouncedContentType::class, $type, 'The type must be `<module>.<thing>`.');
        $this->assertSame($this->announcedContentSourceOwner(), $type->owner(), 'The type must start with the module that registers it.');
    }

    public function test_announced_content_is_asked_through_the_core(): void
    {
        $id = $this->createAnnounceableContent();

        $this->assertSame(
            AnnouncedContentStatus::Announceable,
            $this->announcedContentStatus($id),
            'Return the class from registerAnnouncedContentSources(); if you do, see the warning in the log.',
        );
    }

    public function test_announced_content_withdrawn_since_no_longer_goes_out(): void
    {
        $id = $this->createAnnounceableContent();

        $this->withdrawAnnounceableContent($id);

        $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($id));
    }

    /** On PostgreSQL an id that is not a UUID fails in the query: check it before */
    public function test_announced_content_that_does_not_exist_is_withdrawn_never_a_failure(): void
    {
        foreach ([(string) Str::uuid7(), 'not-an-id', ''] as $id) {
            $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($id, 'https://example.test/x'), "Asked for '{$id}'.");
        }
    }

    /** The queue may build addresses with another host than the request that announced it */
    public function test_announced_content_does_not_depend_on_the_host_of_its_address(): void
    {
        $id = $this->createAnnounceableContent();
        $elsewhere = 'https://another-host.example.test'.parse_url($this->announcedContentUrl($id), PHP_URL_PATH);

        $this->assertSame(AnnouncedContentStatus::Announceable, $this->announcedContentStatus($id, $elsewhere));
    }

    public function test_announced_content_is_the_same_whoever_is_signed_in(): void
    {
        $shown = $this->createAnnounceableContent();
        $withdrawn = $this->createAnnounceableContent();
        $this->withdrawAnnounceableContent($withdrawn);

        foreach ([UserModel::factory()->create(), UserModel::factory()->admin()->create()] as $user) {
            $this->actingAs($user);

            $this->assertSame(AnnouncedContentStatus::Announceable, $this->announcedContentStatus($shown));
            $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($withdrawn));
        }
    }

    /**
     * Asked as a queued job would, with nothing kept from an earlier one. For the module's own tests too:
     * every way its content can stop being announceable.
     *
     * @param  string|null  $url  another address than the one it has now
     */
    protected function announcedContentStatus(string $id, ?string $url = null): AnnouncedContentStatus
    {
        $url ??= $this->announcedContentUrl($id);
        $this->app->forgetScopedInstances();

        return $this->app->make(AnnouncedContentInterface::class)->statusOf($this->announcedContentSource()->type(), $id, $url);
    }
}
