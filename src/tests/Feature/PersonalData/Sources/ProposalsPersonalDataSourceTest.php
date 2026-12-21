<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\PersonalData\Sources\ProposalsPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class ProposalsPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(ProposalsPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['articles', 'events'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        // One still under review (deleted) and one published (its note goes)
        foreach (['pending_review', 'approved'] as $status) {
            $article = ArticleModel::factory()->create();
            DB::table('articles')->where('id', $article->id)->update([
                'proposal_status' => $status,
                'proposed_by' => $subject->userId(),
                'proposal_note' => 'Escribidme a '.$person->email,
                'submitted_at' => now(),
            ]);
        }
    }

    public function test_a_draft_never_sent_is_not_called_returned(): void
    {
        app()->setLocale('es');
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $article = ArticleModel::factory()->create();
        DB::table('articles')->where('id', $article->id)->update(['proposal_status' => 'draft', 'proposed_by' => $subject->userId()]);

        $this->assertSame('Borrador', $this->personalDataSource()->exportFor($subject)->records[0]->fields['Estado']);
    }
}
