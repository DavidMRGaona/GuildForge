<?php

declare(strict_types=1);

namespace Tests\Support\SiteNotifications;

use App\Application\Mail\DTOs\MailDigestLineDTO;
use App\Application\SiteNotifications\Contracts\NamedPeopleSourceInterface;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Application\SiteNotifications\Services\NamedPeopleCheckInterface;
use App\Domain\Mail\Repositories\MailDigestItemRepositoryInterface;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Domain\SiteNotifications\Repositories\SiteNotificationRepositoryInterface;
use App\Domain\SiteNotifications\ValueObjects\SiteNotice;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\SiteNotifications\NamedPeopleSources;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * For a module whose notices name people (core#1152). That a notice says whom it names:
 *
 *     $this->assertNoticeNames([PersonReference::of('my-module.guest', $guest->id)], $notification->toSiteNotification($owner));
 *
 * And that erasing (or deleting) the module's record forgets what other people were told about it:
 *
 *     $guest = PersonReference::of('my-module.guest', $row->id);
 *     $this->keepNoticesNaming($guest);
 *     // …erase the person's data
 *     $this->assertNoNoticeNames($guest);
 *
 * With a source of its own (ModuleServiceProvider::registerNamedPeopleSources(), core#1216), that a
 * notice stored while the person is being erased does not keep their name either, all in one:
 *
 *     $this->assertErasureLeavesNobodyNamed(PersonReference::of('my-module.guest', $row->id), fn () => $this->erase($row));
 */
trait AssertsNamedPeople
{
    /**
     * Exactly these people, its actor counted as an account, and every reference valid.
     *
     * @param  list<PersonReference>  $expected
     */
    protected function assertNoticeNames(array $expected, SiteNotificationDTO|MailDigestLineDTO|null $notice): void
    {
        $this->assertNotNull($notice, 'There is no notice to look at.');

        $named = [];
        foreach ($notice->namedPeople as $person) {
            if ($person->isAbsent()) {
                continue;
            }

            $this->assertTrue($person->isValid(), sprintf('The notice names somebody with an invalid %s: erasing them would not find it.', $person->problem));
            $named[] = $person->value();
        }

        if ($notice->actorId !== null) {
            $named[] = PersonReference::account($notice->actorId)->value();
        }

        $this->assertEqualsCanonicalizing(
            array_map(static fn (PersonReference $person): ?string => $person->value(), $expected),
            array_values(array_unique($named)),
            'The notice does not name these people.',
        );
    }

    /**
     * A notice in somebody else's bell and a line waiting for their digest, both naming the person.
     */
    protected function keepNoticesNaming(PersonReference $person): void
    {
        $this->assertTrue($person->isValid(), sprintf('The reference has an invalid %s.', $person->problem));
        $owner = UserId::fromString((string) UserModel::factory()->create()->id);

        $this->app->make(SiteNotificationRepositoryInterface::class)
            ->deliver($owner, new SiteNotice(category: 'example.named-people', title: 'A notice', url: '/', namedPeople: [$person]));
        $this->app->make(MailDigestItemRepositoryInterface::class)
            ->add($owner, 'example.named-people', 'A line', null, null, null, null, [$person]);

        $this->assertSame([1, 1], $this->noticesNaming($person), 'The notices could not be kept.');
    }

    protected function assertNoNoticeNames(PersonReference $person): void
    {
        $this->assertSame([0, 0], $this->noticesNaming($person), 'Somebody still has a notice, or a line waiting for the digest, that names the person.');
    }

    /**
     * For a module with a source for the type (core#1216). `$erase` is the module's own erasure, in its
     * transaction. It must write on the record (or lock it) before it forgets the notices: the core
     * waits for that row, and one that forgets first leaves a gap no check sees. Then a notice stored
     * just before the erasure ended is forgotten as well.
     *
     * What it cannot see: that the lock is on this very record.
     *
     * @param  Closure(): mixed  $erase
     */
    protected function assertErasureLeavesNobodyNamed(PersonReference $person, Closure $erase): void
    {
        $type = (string) $person->type();
        $source = $this->app->make(NamedPeopleSources::class)->ofOwner(explode('.', $type, 2)[0])[0][$type] ?? null;
        $this->assertInstanceOf(NamedPeopleSourceInterface::class, $source, 'No source answers for the type: return it from registerNamedPeopleSources().');
        $check = $this->app->make(NamedPeopleCheckInterface::class);

        $this->assertTrue(DB::table($source->table())->where('id', $person->id())->exists(), 'The record is not in the table of the source.');
        $this->keepNoticesNaming($person);
        $this->assertFalse($check->afterStoring([$person]), 'Somebody nobody has erased counts as nobody: their notices would go.');
        $this->assertSame([1, 1], $this->noticesNaming($person), 'The notices of somebody nobody has erased are gone.');

        $row = '/^(?:update|delete from) "'.preg_quote($source->table(), '/').'"|^select .* from "'.preg_quote($source->table(), '/').'".* for (?:no key )?update/i';
        /** @var Collection<int, string> $steps  what the erasure took, in order */
        $steps = new Collection;
        DB::listen(static function (QueryExecuted $query) use ($row, $person, $steps): void {
            if (preg_match($row, $query->sql) === 1) {
                $steps->push('record');
            } elseif (str_starts_with($query->sql, 'delete') && in_array($person->value(), $query->bindings, true)) {
                $steps->push('notices');
            }
        });
        $erase();
        $taken = $steps->all();

        $this->assertNoNoticeNames($person);
        $this->assertContains('notices', $taken, 'The erasure does not forget the notices that name the record.');
        $this->assertSame('record', array_first($taken), 'The erasure must write on the record, or lock it, before it forgets the notices.');

        // Stored behind the back of the erasure
        $this->keepNoticesNaming($person);
        $this->assertTrue($check->afterStoring([$person]), 'The source still takes an erased record for somebody.');
        $this->assertNoNoticeNames($person);
    }

    /**
     * An account is looked for among the actors too: what it caused names it as well.
     *
     * @return array{int, int} Notices of the bell and lines of the digest.
     */
    private function noticesNaming(PersonReference $person): array
    {
        $accountId = $person->accountId();

        return [
            DB::table('site_notifications')
                ->whereIn('id', DB::table('site_notification_people')->where('reference', $person->value())->select('site_notification_id'))
                ->when($accountId !== null, static fn (Builder $query) => $query->orWhereJsonContains('actor_ids', $accountId))
                ->count(),
            DB::table('user_mail_digest_items')
                ->whereIn('id', DB::table('user_mail_digest_item_people')->where('reference', $person->value())->select('user_mail_digest_item_id'))
                ->when($accountId !== null, static fn (Builder $query) => $query->orWhere('actor_id', $accountId))
                ->count(),
        ];
    }
}
