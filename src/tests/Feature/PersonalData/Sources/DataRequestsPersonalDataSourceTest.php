<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataRequestModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Requests\AddressMark;
use App\Infrastructure\PersonalData\Requests\PersonalDataRequestLog;
use App\Infrastructure\PersonalData\Sources\DataRequestsPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\TestCase;

/**
 * What the administration did with somebody's data (core#1059): the person learns of it, and it outlives
 * the erasure without the address, to show that the request was answered.
 */
final class DataRequestsPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(DataRequestsPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['personal_data_requests'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $this->handedOver($subject);
    }

    public function test_it_is_kept_until_its_period_ends_with_the_reason(): void
    {
        $this->travelTo('2026-12-24 12:00:00');
        $subject = PersonalDataSubject::forEmail('invitada@example.org');
        $this->handedOver($subject);

        $erasure = $this->erase($subject);

        $this->assertSame(PersonalDataErasureOutcome::RetainedByLaw, $erasure->outcome);
        $this->assertSame('2029-12-24', $erasure->retainedUntil?->format('Y-m-d'));
        $this->assertStringContainsString('art. 5.2', (string) $erasure->retentionReason);
        $this->assertDatabaseCount('personal_data_requests', 1);
    }

    public function test_one_whose_last_day_has_come_goes(): void
    {
        $this->travelTo('2026-12-24 12:00:00');
        $subject = PersonalDataSubject::forEmail('invitada@example.org');
        $this->handedOver($subject);
        $this->travelTo('2029-12-24 08:00:00');

        $this->assertSame(PersonalDataErasureOutcome::Erased, $this->erase($subject)->outcome);
        $this->assertDatabaseCount('personal_data_requests', 0);
    }

    public function test_an_unreadable_period_stops_the_erasure_only_of_whoever_has_entries(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->failing());
        $this->assertSame(PersonalDataErasureOutcome::Erased, $this->erase(PersonalDataSubject::forEmail('nadie@example.org'))->outcome);
        $subject = PersonalDataSubject::forEmail('invitada@example.org');
        $this->handedOver($subject);

        $this->expectException(RetentionPolicyUnavailableException::class);
        $this->erase($subject);
    }

    public function test_the_address_finds_its_entries_whatever_the_capitals_and_is_never_stored(): void
    {
        $this->handedOver(PersonalDataSubject::forEmail(' Invitada@Example.org '));

        $this->assertFalse($this->personalDataSource()->exportFor(PersonalDataSubject::forEmail('invitada@example.org'))->isEmpty());
        $this->assertTrue($this->personalDataSource()->exportFor(PersonalDataSubject::forEmail('otra@example.org'))->isEmpty());
        $this->assertStringNotContainsStringIgnoringCase('invitada', (string) json_encode(DB::table('personal_data_requests')->get()));
    }

    public function test_entries_made_with_an_earlier_application_key_are_still_found(): void
    {
        $this->app->instance(AddressMark::class, new AddressMark('old key'));
        $this->handedOver(PersonalDataSubject::forEmail('invitada@example.org'));
        $this->app->instance(AddressMark::class, new AddressMark('new key', ['old key']));

        $this->assertFalse($this->personalDataSource()->exportFor(PersonalDataSubject::forEmail('invitada@example.org'))->isEmpty());
        $this->app->instance(AddressMark::class, new AddressMark('new key'));
        $this->assertTrue($this->personalDataSource()->exportFor(PersonalDataSubject::forEmail('invitada@example.org'))->isEmpty());
    }

    public function test_an_administrator_gets_what_they_did_and_never_with_whom(): void
    {
        $admin = UserModel::factory()->create();
        $target = UserModel::factory()->create();
        $this->handedOver(PersonalDataSubject::forAccount((string) $target->id), (string) $admin->id);

        $export = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $admin->id));

        $this->assertSame('exported', $export->data['performed'][0]['action']);
        $this->assertStringNotContainsString((string) $target->id, (string) json_encode($export));
        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $this->erase(PersonalDataSubject::forAccount((string) $admin->id))->outcome, 'What they did stays, under an id of nobody.');
        $this->assertDatabaseHas('personal_data_requests', ['user_id' => $target->id]);
    }

    /** The address may have been of another account before (core#1059) */
    public function test_what_was_done_with_somebody_elses_account_is_never_handed_over_with_its_old_address(): void
    {
        $before = UserModel::factory()->create();
        $this->handedOver(PersonalDataSubject::forAccount((string) $before->id, 'compartida@example.org'));
        $now = PersonalDataSubject::forAccount((string) UserModel::factory()->create()->id, 'compartida@example.org');

        $this->assertTrue($this->personalDataSource()->exportFor($now)->isEmpty());
        $this->assertSame(PersonalDataErasureOutcome::Erased, $this->erase($now)->outcome);
        $before->delete();
        $this->assertTrue($this->personalDataSource()->exportFor($now)->isEmpty(), 'A deactivated account is still somebody.');

        $before->forceFill(['anonymized_at' => now()])->save();
        $this->assertFalse($this->personalDataSource()->exportFor($now)->isEmpty(), 'Once it is nobody, whoever has the address finds what was done.');
    }

    public function test_the_person_is_never_told_who_did_it(): void
    {
        $admin = UserModel::factory()->create();
        $target = UserModel::factory()->create();
        $subject = PersonalDataSubject::forAccount((string) $target->id);
        $this->handedOver($subject, (string) $admin->id);

        $this->assertStringNotContainsString((string) $admin->id, (string) json_encode($this->personalDataSource()->exportFor($subject)));
    }

    public function test_the_nightly_cleaning_takes_only_what_is_past_its_period(): void
    {
        $this->travelTo('2026-12-24 12:00:00');
        $this->handedOver(PersonalDataSubject::forEmail('antigua@example.org'));
        $this->travelTo('2028-01-01 12:00:00');
        $this->handedOver(PersonalDataSubject::forEmail('nueva@example.org'));
        $this->travelTo('2029-12-25 12:00:00');

        $this->assertSame(0, Artisan::call('personal-data:prune-requests'));

        $this->assertDatabaseCount('personal_data_requests', 1);
        $this->assertTrue($this->personalDataSource()->exportFor(PersonalDataSubject::forEmail('antigua@example.org'))->isEmpty());
    }

    public function test_nothing_is_cleaned_while_the_period_cannot_be_read(): void
    {
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->failing());
        $this->handedOver(PersonalDataSubject::forEmail('antigua@example.org'));
        $this->travel(20)->years();

        $this->assertSame(0, Artisan::call('personal-data:prune-requests'));

        $this->assertDatabaseCount('personal_data_requests', 1);
    }

    private function handedOver(PersonalDataSubject $subject, ?string $actorId = null): PersonalDataRequestModel
    {
        return $this->app->make(PersonalDataRequestLog::class)->exported($actorId ?? (string) UserModel::factory()->create()->id, $subject, [], new ModulesLeftOutDTO);
    }

    private function erase(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        return DB::transaction(fn (): PersonalDataErasureDTO => $this->personalDataSource()->eraseFor($subject));
    }
}
