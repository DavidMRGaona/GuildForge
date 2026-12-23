<?php

declare(strict_types=1);

namespace Tests\Support\Mail;

use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\DTOs\MailSubjectTitleSourceRegistrationDTO;
use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Application\Mail\Services\MailSubjectTitleSourceRegistryInterface;
use App\Domain\Mail\ValueObjects\MutedMailSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What every source of the titles of muted things must do (core#1229). Extend
 * MailSubjectTitleSourceTestCase, which enables the module before each test, and say how to build the
 * source and the things it names:
 *
 *     final class TableMailSubjectTitleSourceTest extends MailSubjectTitleSourceTestCase
 *     {
 *         protected ?string $moduleName = 'game-tables';
 *
 *         protected function mailSubjectTitleSource(): MailSubjectTitleSourceInterface
 *         {
 *             return $this->app->make(TableMailSubjectTitleSource::class);
 *         }
 *
 *         protected function createTitledSubject(UserModel $account): string
 *         {
 *             return $this->tableCreatedBy($account)->id;
 *         }
 *
 *         protected function createTitledSubjectHiddenFrom(UserModel $account): string
 *         {
 *             return $this->draftOfSomebodyElse()->id;
 *         }
 *
 *         protected function changeSubjectTitle(string $id): string
 *         {
 *             // ...and returns the title it has now
 *         }
 *     }
 *
 * The test methods start with `test_mail_subject_title` so they never clash with the class's own.
 * What they cannot check: every way an account may or may not read a title, which the module tests
 * with mailSubjectTitleFor().
 */
trait MailSubjectTitleSourceContractTests
{
    /** The source under test, built from the container as the core builds it */
    abstract protected function mailSubjectTitleSource(): MailSubjectTitleSourceInterface;

    /** The module that registers the source */
    abstract protected function mailSubjectTitleSourceOwner(): string;

    /** Creates something the account may read; returns the id its mails carry */
    abstract protected function createTitledSubject(UserModel $account): string;

    /** Creates something that exists and the account may not read; returns its id */
    abstract protected function createTitledSubjectHiddenFrom(UserModel $account): string;

    /** Changes what it is called, as people do; returns the title it has now */
    abstract protected function changeSubjectTitle(string $id): string;

    public function test_mail_subject_title_source_type_belongs_to_its_owner(): void
    {
        $type = $this->mailSubjectTitleSource()->type();

        $this->assertSame($type, new MailSubjectDTO($type, 'id', 'Title')->type);
        $this->assertStringStartsWith($this->mailSubjectTitleSourceOwner().'.', $type, 'The type must start with the module that registers it.');
    }

    /** Without it, an activity source of the same type may answer for some things and hide the oversight */
    public function test_mail_subject_title_source_is_registered_by_its_module(): void
    {
        $registered = array_map(
            static fn (MailSubjectTitleSourceRegistrationDTO $registration): string => $registration->class,
            $this->app->make(MailSubjectTitleSourceRegistryInterface::class)->ofOwner($this->mailSubjectTitleSourceOwner()),
        );

        $this->assertContains($this->mailSubjectTitleSource()::class, $registered, 'Return the class from registerMailSubjectTitleSources().');
    }

    public function test_mail_subject_title_shown_is_the_one_of_now_and_none_is_stored(): void
    {
        $account = UserModel::factory()->create();
        $id = $this->createTitledSubject($account);
        $type = $this->mailSubjectTitleSource()->type();
        $this->app->make(MailSubjectMuteServiceInterface::class)->mute($account, new MailSubjectDTO($type, $id, 'The title it had'));

        $title = $this->changeSubjectTitle($id);

        $this->assertSame(
            $title,
            $this->mailSubjectTitleFor($account, $id),
            'See the warning in the log.',
        );
        $this->assertNull(DB::table('user_mail_subject_mutes')->where('user_id', $account->id)->value('label'));
    }

    public function test_mail_subject_title_is_kept_from_whoever_may_not_read_it(): void
    {
        $account = UserModel::factory()->create();
        $shown = $this->createTitledSubject($account);
        $hidden = $this->createTitledSubjectHiddenFrom($account);

        $this->assertSame([$shown], $this->idsTitled([$shown, $hidden], $account));
    }

    /** The copy of somebody's data is made in a queued job, where nobody is signed in */
    public function test_mail_subject_title_is_decided_for_the_account_given_never_for_who_is_signed_in(): void
    {
        $account = UserModel::factory()->create();
        $shown = $this->createTitledSubject($account);
        $hidden = $this->createTitledSubjectHiddenFrom($account);

        Auth::logout();
        $this->assertSame([$shown], $this->idsTitled([$shown, $hidden], $account));

        $this->actingAs(UserModel::factory()->admin()->create());
        $this->assertSame([$shown], $this->idsTitled([$shown, $hidden], $account));
    }

    /** On PostgreSQL an id that is not a UUID fails in the query: check it before */
    public function test_mail_subject_title_of_something_that_does_not_exist_is_left_out(): void
    {
        $account = UserModel::factory()->create();
        $id = $this->createTitledSubject($account);

        $this->assertSame([$id], $this->idsTitled([(string) Str::uuid7(), 'not-an-id', '0', $id], $account));
    }

    public function test_mail_subject_titles_are_read_together(): void
    {
        $account = UserModel::factory()->create();
        $ids = [$this->createTitledSubject($account), $this->createTitledSubject($account), $this->createTitledSubject($account)];
        // Whatever is read once and remembered (roles, settings) counts for neither
        $this->mailSubjectTitleSource()->titles($ids, $account);

        $this->assertSame($this->queriesForTitles([$ids[0]], $account), $this->queriesForTitles($ids, $account), 'More things must not take more queries.');
    }

    /**
     * What the list of muted things shows the account, with nothing kept from an earlier request. For
     * the module's own tests too: every way an account may or may not read a title.
     */
    protected function mailSubjectTitleFor(UserModel $account, string $id): ?string
    {
        $type = $this->mailSubjectTitleSource()->type();
        $this->app->forgetScopedInstances();
        $mutes = $this->app->make(MailSubjectMuteServiceInterface::class);
        $mutes->mute($account, new MailSubjectDTO($type, $id, 'Stored'));

        $muted = array_values(array_filter(
            $mutes->mutedFor($account),
            static fn (MutedMailSubject $subject): bool => $subject->type === $type && $subject->id === $id,
        ));

        $this->assertCount(1, $muted);

        return $muted[0]->label;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> those the source names; PHP turns the keys that are numbers into int
     */
    private function idsTitled(array $ids, UserModel $account): array
    {
        return array_map(strval(...), array_keys($this->mailSubjectTitleSource()->titles($ids, $account)));
    }

    /**
     * @param  list<string>  $ids
     */
    private function queriesForTitles(array $ids, UserModel $account): int
    {
        $source = $this->mailSubjectTitleSource();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $source->titles($ids, $account);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }
}
