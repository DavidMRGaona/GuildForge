<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\Mail\Services\MailSubjectLinkMuteInterface;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataSourceExportDTO;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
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

    /**
     * A thing muted from a mail may have no title (core#1206): the copy says so instead of failing.
     */
    public function test_a_mute_without_title_is_exported(): void
    {
        $user = UserModel::factory()->create();
        $this->app->make(MailSubjectLinkMuteInterface::class)->mute($user, 'surveys.survey', 's-1', null);

        $export = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount($user->id));

        $this->assertNull($export->data['mutes'][0]['label']);
        $this->assertContains(__('personal_data.values.none'), $export->records[0]->fields);
    }

    /**
     * One source that fails leaves the person without any of their data, not only without that part.
     */
    public function test_a_mute_without_title_does_not_cost_the_whole_copy(): void
    {
        $user = UserModel::factory()->create();
        $this->app->make(MailSubjectLinkMuteInterface::class)->mute($user, 'surveys.survey', 's-1', null);

        $copy = $this->app->make(PersonalDataReaderInterface::class)->exportFor(PersonalDataSubject::forAccount($user->id));

        $this->assertSame([], $copy->failedSources);
        $this->assertContains('core.mail-subject-mutes', array_map(static fn (PersonalDataSourceExportDTO $source): string => $source->key, $copy->exports));
    }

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
        DB::table('user_mail_subject_mutes')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) $subject->userId(), 'subject_type' => 'core.conversation', 'subject_id' => (string) Str::uuid(), 'label' => 'Conversación con '.$person->name(), 'type_label' => 'Mensajes', 'created_at' => now(), 'updated_at' => now()]);
    }
}
