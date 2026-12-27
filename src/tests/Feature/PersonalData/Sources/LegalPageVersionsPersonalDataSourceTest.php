<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Sources\LegalPageVersionsPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class LegalPageVersionsPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(LegalPageVersionsPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['legal_page_versions', 'legal_page_version_coverings'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $version = $this->version('politica-de-cookies', 'saved', $subject->userId(), '<p>Texto</p>');
        $this->covering($version, $subject->userId(), '2026-06-01 00:00:00');
    }

    public function test_it_tells_which_pages_the_person_saved_and_when_never_the_text(): void
    {
        app()->setLocale('es');
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $other = (string) UserModel::factory()->create()->id;
        $this->version('aviso-legal', 'saved', $subject->userId(), '<p>Secreto del aviso</p>', '2026-03-01 10:00:00');
        $this->version('aviso-legal', 'restored', $subject->userId(), '<p>Otro</p>', '2026-04-01 10:00:00');
        $this->version('aviso-legal', 'saved', $other, '<p>De otra persona</p>', '2026-05-01 10:00:00');

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertSame(['saved', 'restored'], array_column($export->data['versions'], 'reason'));
        $this->assertCount(2, $export->records);
        $everything = (string) json_encode($export);
        $this->assertStringNotContainsString('Secreto del aviso', $everything);
        $this->assertStringNotContainsString($other, $everything);
        $this->assertStringNotContainsString('personal_data.sources', $everything, 'Every page and reason has its words.');
    }

    public function test_it_tells_every_covering_of_a_datum_with_the_page_and_the_day_never_what_it_said(): void
    {
        app()->setLocale('es');
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $other = (string) UserModel::factory()->create()->id;
        $version = $this->version('aviso-legal', 'saved', $other, '<p>[dato retirado]</p>');
        $this->covering($version, $other, '2026-05-01 00:00:00');
        $this->covering($version, $subject->userId(), '2026-06-01 00:00:00');
        $this->covering($version, $subject->userId(), '2026-07-01 00:00:00');

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertSame([['aviso-legal', 'covered'], ['aviso-legal', 'covered']], array_map(static fn (array $row): array => [$row['page'], $row['reason']], $export->data['versions']));
        // Only the day is kept: an hour would be made up
        $this->assertSame(['2026-06-01', '2026-07-01'], array_column($export->data['versions'], 'at'));
        $this->assertContains('01/06/2026', $export->records[0]->fields);
        $this->assertCount(2, $export->records);
        $this->assertStringNotContainsString('dato retirado', (string) json_encode($export));
        $this->assertStringNotContainsString('personal_data.sources', (string) json_encode($export));
    }

    public function test_the_history_stays_when_the_person_is_erased_and_who_covered_a_datum_goes(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $other = (string) UserModel::factory()->create()->id;
        $version = $this->version('aviso-legal', 'saved', $subject->userId(), '<p>Texto</p>');
        $this->covering($version, $subject->userId(), '2026-06-01 00:00:00');
        $this->covering($version, $other, '2026-07-01 00:00:00');

        $erasure = DB::transaction(fn () => $this->personalDataSource()->eraseFor($subject));

        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $erasure->outcome);
        $this->assertDatabaseHas('legal_page_versions', ['changed_by' => $subject->userId()]);
        $this->assertSame([null, $other], DB::table('legal_page_version_coverings')->orderBy('covered_at')->pluck('covered_by')->all());
    }

    private function covering(string $version, ?string $userId, string $at): void
    {
        DB::table('legal_page_version_coverings')->insert(['id' => (string) Str::uuid7(), 'version_id' => $version, 'covered_by' => $userId, 'covered_at' => $at]);
    }

    private function version(string $page, string $reason, ?string $userId, string $content, string $at = '2026-01-01 10:00:00'): string
    {
        $id = (string) Str::uuid7();
        DB::table('legal_page_versions')->insert([
            'id' => $id, 'page' => $page, 'kind' => 'own', 'reason' => $reason, 'content' => $content,
            'rendered' => $content, 'published' => true, 'fingerprint' => str_repeat('a', 64), 'changed_by' => $userId, 'created_at' => $at,
        ]);

        return $id;
    }
}
