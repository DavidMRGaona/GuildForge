<?php

declare(strict_types=1);

namespace Tests\Feature\Mail\Subjects;

use App\Application\Activity\Services\ActivitySourceRegistryInterface;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Mail\Services\MailSubjectTitleSourceRegistryInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Tests\Support\Activity\DescribingActivitySource;
use Tests\Support\Mail\FakeMailSubjectTitleSource;
use Tests\TestCase;

/**
 * A module says what the things it tells people about are called now (core#1229), also those the
 * activity sources do not count yet. While it cannot answer, its things show no title.
 */
final class ModuleTitlesOfMutedThingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string TYPE = 'example-module.thing';

    private const string OLD_TITLE = 'Homenaje a Marta Ruiz';

    private UserModel $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = UserModel::factory()->create();
    }

    public function test_the_module_names_its_things_for_the_account(): void
    {
        $source = $this->offer(new FakeMailSubjectTitleSource);
        $source->set('t-1', 'Los ecos', $this->user);
        $source->set('t-2', 'La cripta', UserModel::factory()->create());
        $this->store(self::TYPE, 't-1', 't-2', 't-3');

        $this->assertSame(['t-1' => 'Los ecos', 't-2' => null, 't-3' => null], $this->titles());
        $this->assertCount(1, $source->asked, 'Those of one type are asked together.');
    }

    public function test_it_is_asked_instead_of_the_activity_source_of_the_same_type(): void
    {
        $this->describeAsActivity();
        $this->store(self::TYPE, 't-1', 't-2');
        $this->assertSame(['t-1' => 'Actividad', 't-2' => 'Actividad'], $this->titles());

        $this->offer(new FakeMailSubjectTitleSource)->set('t-1', 'Los ecos');

        // The one it does not name is not asked for elsewhere: the account may not read it
        $this->assertSame(['t-1' => 'Los ecos', 't-2' => null], $this->titles());
    }

    public function test_a_type_nobody_offers_keeps_the_stored_title(): void
    {
        $this->offer(new FakeMailSubjectTitleSource);
        $this->store('example-module.other', 'o-1');

        $this->assertSame(['o-1' => self::OLD_TITLE], $this->titles());
    }

    public function test_ids_that_are_numbers_or_written_in_capitals_find_their_title(): void
    {
        $uuid = (string) Str::uuid7();
        $source = $this->offer(new FakeMailSubjectTitleSource(answer: static fn (array $ids): array => [7 => 'Siete', $uuid => 'Los ecos']));
        $this->store(self::TYPE, '7', strtoupper($uuid));

        $this->assertEquals([7 => 'Siete', strtoupper($uuid) => 'Los ecos'], $this->titles());
        // As text, though PHP turns the keys that are numbers into int
        $this->assertContains('7', $source->asked[0]);
    }

    public function test_an_answer_that_is_not_a_title_costs_that_thing_alone(): void
    {
        $this->offer(new FakeMailSubjectTitleSource(answer: static fn (): array => [
            't-1' => 'Los ecos',
            't-2' => new stdClass,
            't-3' => "\u{200B}",
            't-4' => "\xB1\x31",
            't-5' => '   ',
            'unasked' => 'Otra cosa',
        ]));
        $this->store(self::TYPE, 't-1', 't-2', 't-3', 't-4', 't-5');

        $this->assertSame(['t-1' => 'Los ecos', 't-2' => null, 't-3' => null, 't-4' => null, 't-5' => null], $this->titles());
    }

    public function test_a_source_that_throws_shows_none_and_never_logs_a_title(): void
    {
        $this->describeAsActivity();
        $this->offer(new FakeMailSubjectTitleSource(answer: static fn (): array => throw new RuntimeException(self::OLD_TITLE)));
        $this->store(self::TYPE, 't-1');
        $log = Log::spy();

        $this->assertSame(['t-1' => null], $this->titles());
        $this->assertWarnedOnceWithoutTitles($log);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenSources(): iterable
    {
        yield 'cannot be built' => ['test.unbuildable'];
        yield 'is not a source' => [stdClass::class];
        yield 'has the type of another module' => ['test.foreign'];
        yield 'has an invalid type' => ['test.invalid'];
    }

    /**
     * Nobody can tell which type it was going to offer.
     */
    #[DataProvider('brokenSources')]
    public function test_a_broken_source_leaves_the_other_things_of_its_module_alone_without_title(string $class): void
    {
        $this->app->bind('test.unbuildable', static fn () => throw new RuntimeException(self::OLD_TITLE));
        $this->app->bind('test.foreign', static fn (): FakeMailSubjectTitleSource => new FakeMailSubjectTitleSource('another-module.thing'));
        $this->app->bind('test.invalid', static fn (): FakeMailSubjectTitleSource => new FakeMailSubjectTitleSource('example-module'));
        $this->registry()->register($class, 'example-module');
        $this->offer(new FakeMailSubjectTitleSource)->set('t-1', 'Los ecos');
        $this->store(self::TYPE, 't-1');
        $this->store('example-module.other', 'o-1');
        $this->store('another-module.thing', 'a-1');
        $log = Log::spy();

        $this->assertSame(['a-1' => self::OLD_TITLE, 'o-1' => null, 't-1' => 'Los ecos'], $this->titles());
        $this->assertWarnedOnceWithoutTitles($log);
    }

    public function test_two_sources_of_one_type_name_nothing(): void
    {
        foreach (['test.first', 'test.second'] as $id) {
            $this->app->bind($id, static fn (): FakeMailSubjectTitleSource => new FakeMailSubjectTitleSource(answer: static fn (): array => ['t-1' => 'Los ecos']));
            $this->registry()->register($id, 'example-module');
        }
        $this->store(self::TYPE, 't-1');

        $this->assertSame(['t-1' => null], $this->titles());
    }

    public function test_a_module_whose_hook_threw_shows_no_titles(): void
    {
        $this->registry()->markUnreadable('example-module');
        $this->store(self::TYPE, 't-1');
        $this->store('another-module.thing', 'a-1');

        $this->assertSame(['a-1' => self::OLD_TITLE, 't-1' => null], $this->titles());
    }

    public function test_no_module_can_name_the_things_of_the_core(): void
    {
        $this->app->bind('test.core', static fn (): FakeMailSubjectTitleSource => new FakeMailSubjectTitleSource('core.event', static fn (array $ids): array => array_fill_keys($ids, 'Falso')));
        $this->registry()->register('test.core', 'example-module');
        $this->registry()->register('test.core', 'core');
        $this->store('core.event', (string) Str::uuid7());

        $this->assertSame([null], array_values($this->titles()));
    }

    public function test_the_title_is_not_stored_when_muting_and_goes_in_the_copy_of_the_data(): void
    {
        $this->offer(new FakeMailSubjectTitleSource)->set('t-1', 'Los ecos', $this->user);

        $this->mutes()->mute($this->user, new MailSubjectDTO(self::TYPE, 't-1', self::OLD_TITLE));

        $this->assertNull(DB::table('user_mail_subject_mutes')->value('label'));
        $copy = $this->app->make(PersonalDataReaderInterface::class)->exportFrom('core.mail-subject-mutes', PersonalDataSubject::forAccount($this->user->id));
        $this->assertStringContainsString('Los ecos', json_encode($copy->export?->export->data, JSON_THROW_ON_ERROR));
    }

    private function offer(FakeMailSubjectTitleSource $source): FakeMailSubjectTitleSource
    {
        $this->app->instance(FakeMailSubjectTitleSource::class, $source);
        $this->registry()->register(FakeMailSubjectTitleSource::class, 'example-module');

        return $source;
    }

    private function describeAsActivity(): void
    {
        $this->app->bind(DescribingActivitySource::class, static fn (): DescribingActivitySource => new DescribingActivitySource(
            static fn (array $ids): array => array_merge(...array_map(static fn (string $id): array => DescribingActivitySource::titled($id, 'Actividad'), $ids)),
        ));
        $this->app->make(ActivitySourceRegistryInterface::class)->register(DescribingActivitySource::class, 'example-module');
    }

    private function store(string $type, string ...$ids): void
    {
        foreach ($ids as $id) {
            DB::table('user_mail_subject_mutes')->insert([
                'id' => (string) Str::uuid7(),
                'user_id' => $this->user->id,
                'subject_type' => $type,
                'subject_id' => $id,
                'label' => self::OLD_TITLE,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * @return array<array-key, string|null> by id
     */
    private function titles(): array
    {
        $titles = [];
        foreach ($this->mutes()->mutedFor($this->user) as $muted) {
            $titles[$muted->id] = $muted->label;
        }
        ksort($titles, SORT_STRING);

        return $titles;
    }

    private function assertWarnedOnceWithoutTitles(MockInterface $log): void
    {
        $log->shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message, array $context): bool => ! str_contains($message.print_r($context, true), 'Marta'),
        );
    }

    private function mutes(): MailSubjectMuteServiceInterface
    {
        return $this->app->make(MailSubjectMuteServiceInterface::class);
    }

    private function registry(): MailSubjectTitleSourceRegistryInterface
    {
        return $this->app->make(MailSubjectTitleSourceRegistryInterface::class);
    }
}
