<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\LegalPageVersionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Sources\AccountPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class AccountPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(AccountPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['users', 'password_reset_tokens', 'account_inactivity_notices', 'deactivated_accounts', 'account_deactivation_reasons'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        // The account comes with the subject. A link to reset the password names it by its address
        $this->assertTrue($subject->isAccount());
        $this->askForResetLink($person->email);
        $this->warnForLackOfUse((string) $subject->userId());
        $this->keepDeactivated((string) $subject->userId());
        DB::table('account_deactivation_reasons')->insert(['id' => (string) Str::uuid(), 'user_id' => $subject->userId(), 'reason' => 'Publicó el teléfono '.$person->phone, 'created_at' => now()]);
    }

    public function test_why_it_was_deactivated_is_in_the_copy_and_goes_with_it(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $field = __('personal_data.sources.account.fields.deactivation_reason');
        $this->assertArrayNotHasKey($field, $this->personalDataSource()->exportFor($subject)->records[0]->fields);
        DB::table('account_deactivation_reasons')->insert(['id' => (string) Str::uuid(), 'user_id' => $subject->userId(), 'reason' => 'Has enviado spam.', 'created_at' => now()]);

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertSame('Has enviado spam.', $export->data['deactivation_reason']);
        $this->assertSame('Has enviado spam.', $export->records[0]->fields[$field]);

        DB::transaction(fn (): mixed => $this->personalDataSource()->eraseFor($subject));

        $this->assertDatabaseCount('account_deactivation_reasons', 0);
    }

    public function test_until_when_a_deactivated_account_is_kept_is_in_the_copy_and_goes_with_it(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $kept = __('personal_data.sources.account.fields.deactivated_kept_at');
        $this->assertArrayNotHasKey($kept, $this->personalDataSource()->exportFor($subject)->records[0]->fields);
        $this->keepDeactivated((string) $subject->userId());

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertStringStartsWith('2028-02-20', (string) $export->data['deactivated_kept_at']);
        $this->assertStringStartsWith('2030-01-21', (string) $export->data['anonymization_notice_sent_at']);
        $this->assertStringStartsWith('2030-02-20', (string) $export->data['anonymized_from']);
        $this->assertStringStartsWith('20/02/2028', $export->records[0]->fields[$kept]);
        $this->assertStringStartsWith('20/02/2030', $export->records[0]->fields[__('personal_data.sources.account.fields.anonymized_from')]);

        DB::transaction(fn (): mixed => $this->personalDataSource()->eraseFor($subject));

        $this->assertDatabaseCount('deactivated_accounts', 0);
    }

    public function test_when_it_was_last_used_and_the_warning_are_in_the_copy_and_go_with_the_account(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $never = $this->personalDataSource()->exportFor($subject);
        $this->assertNull($never->data['last_active_at']);
        $this->assertNull($never->data['inactivity_notice_sent_at']);
        $this->assertArrayNotHasKey(__('personal_data.sources.account.fields.inactivity_notice_sent_at'), $never->records[0]->fields);
        DB::table('users')->where('id', $subject->userId())->update(['last_active_at' => '2026-01-15 10:00:00']);
        $this->warnForLackOfUse((string) $subject->userId());

        $arrived = $this->personalDataSource()->exportFor($subject);
        $this->assertNull($arrived->data['inactivity_notice_undelivered_at']);
        $this->assertArrayNotHasKey(__('personal_data.sources.account.fields.inactivity_notice_undelivered_at'), $arrived->records[0]->fields);
        DB::table('account_inactivity_notices')->update(['undelivered_at' => '2027-12-17 10:00:00']);

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertStringStartsWith('2027-12-17', (string) $export->data['inactivity_notice_undelivered_at']);
        $this->assertStringStartsWith('17/12/2027', $export->records[0]->fields[__('personal_data.sources.account.fields.inactivity_notice_undelivered_at')]);
        $this->assertStringStartsWith('2026-01-15', (string) $export->data['last_active_at']);
        $this->assertStringStartsWith('2027-12-16', (string) $export->data['inactivity_notice_sent_at']);
        $this->assertStringStartsWith('2028-01-15', (string) $export->data['inactivity_leaves_at']);
        $this->assertStringStartsWith('15/01/2026', $export->records[0]->fields[__('personal_data.sources.account.fields.last_active_at')]);
        $this->assertArrayHasKey(__('personal_data.sources.account.fields.inactivity_notice_sent_at'), $export->records[0]->fields);

        DB::transaction(fn (): mixed => $this->personalDataSource()->eraseFor($subject));

        $this->assertNull(DB::table('users')->where('id', $subject->userId())->value('last_active_at'));
        $this->assertDatabaseCount('account_inactivity_notices', 0);
    }

    public function test_the_terms_accepted_are_in_the_copy_with_the_day_of_their_version_and_go_with_the_account(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $accepted = __('personal_data.sources.account.fields.terms_accepted_at');
        $version = __('personal_data.sources.account.fields.terms_version');
        $id = (string) Str::uuid7();
        LegalPageVersionModel::query()->create(['id' => $id, 'page' => 'terminos-y-condiciones', 'kind' => 'own', 'reason' => 'saved', 'content' => '<p>Condiciones</p>', 'rendered' => '<p>Condiciones</p>', 'published' => true, 'fingerprint' => str_repeat('a', 64), 'created_at' => '2027-01-12 10:00:00']);
        DB::table('users')->where('id', $subject->userId())->update(['terms_accepted_at' => '2027-02-03 10:00:00', 'terms_version_id' => $id]);

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertStringStartsWith('2027-02-03', (string) $export->data['terms_accepted_at']);
        $this->assertSame($id, $export->data['terms_version_id']);
        $this->assertStringStartsWith('2027-01-12', (string) $export->data['terms_version_saved_at']);
        $this->assertStringStartsWith('03/02/2027', $export->records[0]->fields[$accepted]);
        $this->assertStringContainsString('12/01/2027', $export->records[0]->fields[$version]);
        $this->assertStringContainsString($id, $export->records[0]->fields[$version]);

        // A datum covered in that version changes nothing of what was accepted
        LegalPageVersionModel::query()->whereKey($id)->update(['redacted_at' => '2027-05-01 10:00:00', 'rendered' => '<p>[dato tapado]</p>', 'fingerprint' => '']);
        $this->assertEquals($export, $this->personalDataSource()->exportFor($subject));

        DB::transaction(fn (): mixed => $this->personalDataSource()->eraseFor($subject));

        $this->assertNull(DB::table('users')->where('id', $subject->userId())->value('terms_accepted_at'));
        $this->assertNull(DB::table('users')->where('id', $subject->userId())->value('terms_version_id'));
    }

    public function test_the_copy_says_when_the_version_accepted_was_not_noted_or_is_gone(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $version = __('personal_data.sources.account.fields.terms_version');
        DB::table('users')->where('id', $subject->userId())->update(['terms_accepted_at' => '2027-02-03 10:00:00']);

        $this->assertSame(__('personal_data.sources.account.terms_version_unknown'), $this->personalDataSource()->exportFor($subject)->records[0]->fields[$version]);

        $gone = (string) Str::uuid7();
        DB::table('users')->where('id', $subject->userId())->update(['terms_version_id' => $gone]);
        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertSame($gone, $export->data['terms_version_id']);
        $this->assertNull($export->data['terms_version_saved_at']);
        $this->assertSame(__('personal_data.sources.account.terms_version_gone', ['id' => $gone]), $export->records[0]->fields[$version]);
    }

    public function test_an_account_that_was_asked_nothing_has_nothing_about_the_terms(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertNull($export->data['terms_accepted_at']);
        $this->assertArrayNotHasKey(__('personal_data.sources.account.fields.terms_accepted_at'), $export->records[0]->fields);
        $this->assertArrayNotHasKey(__('personal_data.sources.account.fields.terms_version'), $export->records[0]->fields);
    }

    public function test_the_picture_is_deleted_only_once_the_erasure_commits(): void
    {
        Storage::fake('images');
        Storage::disk('images')->put('avatars/ana.jpg', 'image');
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        UserModel::query()->whereKey($subject->userId())->update(['avatar_public_id' => 'avatars/ana.jpg']);

        try {
            DB::transaction(function () use ($subject): void {
                $this->personalDataSource()->eraseFor($subject);

                throw new RuntimeException('a later source failed');
            });
        } catch (RuntimeException) {
            // Rolled back
        }

        Storage::disk('images')->assertExists('avatars/ana.jpg');
        $this->assertSame('avatars/ana.jpg', UserModel::query()->whereKey($subject->userId())->value('avatar_public_id'));

        DB::transaction(fn (): mixed => $this->personalDataSource()->eraseFor($subject));

        Storage::disk('images')->assertMissing('avatars/ana.jpg');
        $this->assertNull(UserModel::query()->whereKey($subject->userId())->value('avatar_public_id'));
    }

    public function test_roles_show_the_name_the_site_gives_them(): void
    {
        $user = UserModel::factory()->create();
        $role = RoleModel::query()->firstOrCreate(['name' => 'board-member'], ['display_name' => 'Junta directiva']);
        $user->roles()->syncWithoutDetaching([$role->id]);

        $export = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $user->id));

        $this->assertStringContainsString('Junta directiva', implode(' ', $export->records[0]->fields));
        $this->assertStringNotContainsString('board-member', implode(' ', $export->records[0]->fields));
        $this->assertContains('board-member', $export->data['roles']);
    }

    public function test_the_copy_says_when_the_reset_link_was_asked_for_and_never_holds_it(): void
    {
        $this->freezeSecond();
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $before = $this->personalDataSource()->exportFor($subject);
        $this->askForResetLink($person->email);

        $export = $this->personalDataSource()->exportFor($subject);

        $label = __('personal_data.sources.account.fields.password_reset_requested_at');
        $this->assertNull($before->data['password_reset_requested_at']);
        $this->assertArrayNotHasKey($label, $before->records[0]->fields);
        $this->assertSame($export->data['created_at'], $export->data['password_reset_requested_at']);
        $this->assertArrayHasKey($label, $export->records[0]->fields);
        $this->assertStringNotContainsString('the-hash', json_encode($export->data).json_encode($export->records));
    }

    public function test_a_failed_erasure_keeps_the_reset_link(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->askForResetLink($person->email);

        try {
            DB::transaction(function () use ($subject): void {
                $this->personalDataSource()->eraseFor($subject);

                throw new RuntimeException('a later source failed');
            });
        } catch (RuntimeException) {
            // Rolled back
        }

        $this->assertDatabaseCount('password_reset_tokens', 1);
    }

    private function warnForLackOfUse(string $userId): void
    {
        DB::table('account_inactivity_notices')->insert(['user_id' => $userId, 'sent_at' => '2027-12-16 10:00:00', 'leaves_at' => '2028-01-15 10:00:00']);
    }

    private function keepDeactivated(string $userId): void
    {
        $notice = (string) Str::uuid7();
        DB::table('deactivated_account_notices')->insert(['id' => $notice, 'created_at' => '2030-01-21 10:00:00', 'sent_at' => '2030-01-21 10:00:00']);
        DB::table('deactivated_accounts')->insert(['user_id' => $userId, 'kept_at' => '2028-02-20 10:00:00', 'notice_id' => $notice, 'erases_at' => '2030-02-20 10:00:00']);
    }

    private function askForResetLink(string $email): void
    {
        DB::table('password_reset_tokens')->insert(['email' => $email, 'token' => 'the-hash', 'created_at' => now()]);
    }
}
