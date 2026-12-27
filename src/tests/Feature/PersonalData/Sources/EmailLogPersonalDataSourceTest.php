<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\Mail\Enums\EmailStatus;
use App\Domain\Mail\Repositories\EmailLogRepositoryInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\EmailLogModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Batches\RowsInBatches;
use App\Infrastructure\PersonalData\Sources\EmailLogPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

/**
 * The log of mails sent (core#1140) is found by the address alone: an account's when it is verified,
 * or anybody's who never had one.
 */
final class EmailLogPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(EmailLogPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['email_logs'];
    }

    protected function storesDataOfEmailsWithoutAccount(): bool
    {
        return true;
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        EmailLogModel::factory()->failed()->create([
            'recipient' => $person->email,
            'subject' => 'Hola, '.$person->name(),
            'error_message' => 'Mailbox of '.$person->name().' is full',
            'metadata' => ['to' => $person->email, 'phone' => $person->phone],
        ]);
    }

    public function test_the_export_tells_when_what_and_how_it_went(): void
    {
        EmailLogModel::factory()->bounced()->create(['recipient' => 'Ana@Example.org', 'subject' => 'Tu reserva', 'error_message' => 'Mailbox full']);

        $export = $this->personalDataSource()->exportFor(PersonalDataSubject::forEmail('ana@example.org'));

        $this->assertCount(1, $export->data['mails']);
        $this->assertSame(['sent_at', 'subject', 'status'], array_keys($export->data['mails'][0]));
        $this->assertSame('Tu reserva', $export->data['mails'][0]['subject']);
        $this->assertSame('bounced', $export->data['mails'][0]['status']);
        $this->assertContains(EmailStatus::Bounced->label(), $export->records[0]->fields);
    }

    public function test_an_account_without_a_verified_address_finds_nothing(): void
    {
        $user = UserModel::factory()->create(['email' => 'ana@example.org']);
        EmailLogModel::factory()->create(['recipient' => 'ana@example.org']);
        $subject = PersonalDataSubject::forAccount((string) $user->id);

        $this->assertTrue($this->personalDataSource()->exportFor($subject)->isEmpty());
        $this->personalDataSource()->eraseFor($subject);

        $this->assertDatabaseHas('email_logs', ['recipient' => 'ana@example.org']);
    }

    /** What the core does not know belongs to the account waits for the period, or for a request about that address */
    public function test_a_previous_address_is_only_found_by_asking_for_it(): void
    {
        $user = UserModel::factory()->create(['email' => 'new@example.org', 'email_verified_at' => now()]);
        EmailLogModel::factory()->create(['recipient' => 'old@example.org']);

        $this->personalDataSource()->eraseFor(PersonalDataSubject::forAccount((string) $user->id, 'new@example.org'));
        $this->assertDatabaseHas('email_logs', ['recipient' => 'old@example.org']);

        $this->personalDataSource()->eraseFor(PersonalDataSubject::forEmail('old@example.org'));
        $this->assertDatabaseMissing('email_logs', ['recipient' => 'old@example.org']);
    }

    public function test_erasing_keeps_what_the_figures_count(): void
    {
        $log = EmailLogModel::factory()->bounced()->create(['recipient' => 'ana@example.org', 'created_at' => now()->subHour()]);
        $before = $log->refresh();

        $erasure = $this->personalDataSource()->eraseFor(PersonalDataSubject::forEmail('ana@example.org'));

        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $erasure->outcome);
        $after = EmailLogModel::query()->findOrFail($log->id);
        $this->assertSame('', $after->recipient);
        $this->assertNull($after->subject);
        $this->assertNull($after->error_message);
        $this->assertNull($after->metadata);
        $this->assertNull($after->message_id);
        $this->assertSame(EmailStatus::Bounced, $after->status);
        $this->assertSame('smtp', $after->mailer);
        $this->assertEquals($before->created_at, $after->created_at);
        $this->assertEquals($before->sent_at, $after->sent_at);
        $this->assertSame(1, app(EmailLogRepositoryInterface::class)->countTakenByProviderSince(now()->subDay()));
    }

    public function test_an_address_the_site_sent_from_goes_from_the_mails_to_others_too(): void
    {
        $log = EmailLogModel::factory()->create(['recipient' => 'luis@example.org', 'sender' => 'Ana@example.org', 'subject' => 'Hola']);

        $this->personalDataSource()->eraseFor(PersonalDataSubject::forEmail('ana@example.org'));

        $log->refresh();
        $this->assertNull($log->sender);
        $this->assertSame('luis@example.org', $log->recipient);
        $this->assertSame('Hola', $log->subject);
    }

    public function test_a_late_notice_about_an_erased_mail_writes_nothing(): void
    {
        $log = EmailLogModel::factory()->create(['recipient' => 'ana@example.org', 'message_id' => 'provider-1']);
        $this->personalDataSource()->eraseFor(PersonalDataSubject::forEmail('ana@example.org'));

        app(EmailLogRepositoryInterface::class)->updateStatusByMessageId('provider-1', EmailStatus::Failed, ['ana@example.org'], 'ana@example.org does not exist');

        $log->refresh();
        $this->assertSame(EmailStatus::Sent, $log->status);
        $this->assertNull($log->error_message);
    }

    /** Read by the notice just before, erased before it writes */
    public function test_a_notice_under_way_when_the_mail_is_erased_writes_nothing(): void
    {
        $log = EmailLogModel::factory()->create(['recipient' => 'ana@example.org', 'message_id' => 'provider-1']);
        EmailLogModel::retrieved(static function (EmailLogModel $read): void {
            DB::table('email_logs')->where('id', $read->id)->update(['recipient' => '', 'message_id' => null]);
        });

        app(EmailLogRepositoryInterface::class)->updateStatusByMessageId('provider-1', EmailStatus::Failed, ['ana@example.org'], 'late');

        $stored = DB::table('email_logs')->where('id', $log->id)->first();
        $this->assertSame('sent', $stored?->status);
        $this->assertNull($stored->error_message);
    }

    /** A single row left under an identifier is marked whatever the address says */
    public function test_a_late_notice_about_the_erased_person_never_marks_who_got_the_same_mail(): void
    {
        EmailLogModel::factory()->create(['recipient' => 'ana@example.org', 'message_id' => 'provider-1']);
        $other = EmailLogModel::factory()->create(['recipient' => 'luis@example.org', 'message_id' => 'provider-1', 'subject' => 'Hola']);
        $this->personalDataSource()->eraseFor(PersonalDataSubject::forEmail('ana@example.org'));

        app(EmailLogRepositoryInterface::class)->updateStatusByMessageId('provider-1', EmailStatus::Bounced, ['ana@example.org']);

        $other->refresh();
        $this->assertSame(EmailStatus::Sent, $other->status);
        $this->assertSame('luis@example.org', $other->recipient);
        $this->assertSame('Hola', $other->subject);
    }

    /** The account goes last, so its address is still known when the log is cleaned */
    public function test_anonymizing_an_account_cleans_its_mails(): void
    {
        $user = UserModel::factory()->create(['email' => 'ana@example.org', 'email_verified_at' => now()]);
        EmailLogModel::factory()->create(['recipient' => 'ana@example.org']);

        app(UserServiceInterface::class)->anonymize((string) $user->id);

        $this->assertSame([''], EmailLogModel::query()->pluck('recipient')->all());
    }

    /** core#1093: more than fit in a batch, all of the same second */
    public function test_every_mail_comes_once_however_many_there_are(): void
    {
        $rows = RowsInBatches::SIZE + 5;
        DB::table('email_logs')->insert(array_map(static fn (int $n): array => ['id' => (string) Str::uuid(), 'recipient' => ' Ana@Example.org', 'subject' => 'Correo '.$n, 'status' => 'sent', 'created_at' => '2026-01-01 10:00:00'], range(1, $rows)));

        $export = $this->personalDataExportedFor(PersonalDataSubject::forEmail('ana@example.org'));

        $this->assertSame(['mails'], array_keys($export->data));
        $this->assertCount($rows, array_unique(array_column($export->data['mails'], 'subject')));
        $this->assertCount($rows, $export->records);
    }
}
