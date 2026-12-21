<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\PersonalData\Sources\MailSubjectMutesPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class MailSubjectMutesPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(MailSubjectMutesPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['user_mail_subject_mutes'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        DB::table('user_mail_subject_mutes')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) $subject->userId(), 'subject_type' => 'core.conversation', 'subject_id' => (string) Str::uuid(), 'label' => 'Conversación con '.$person->name(), 'type_label' => 'event_changes.subject_type', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_kind_is_shown_by_its_name_and_left_out_when_nobody_translates_it(): void
    {
        app()->setLocale('es');
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        foreach (['event_changes.subject_type', 'old-module::messages.thing'] as $type) {
            DB::table('user_mail_subject_mutes')->insert(['id' => (string) Str::uuid(), 'user_id' => $subject->userId(), 'subject_type' => 'core.event', 'subject_id' => (string) Str::uuid(), 'label' => 'Torneo de otoño', 'type_label' => $type, 'created_at' => $type === 'event_changes.subject_type' ? now()->subDay() : now(), 'updated_at' => now()]);
        }

        $records = $this->personalDataSource()->exportFor($subject)->records;

        $this->assertSame([__('event_changes.subject_type'), '—'], [$records[0]->fields['Tipo'], $records[1]->fields['Tipo']]);
        $this->assertNotSame('event_changes.subject_type', $records[0]->fields['Tipo']);
    }
}
