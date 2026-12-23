<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\Proposals\Services\EventProposalRequestRegistryInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\Proposals\Enums\ProposalStatus;
use App\Infrastructure\Persistence\Eloquent\Models\ArticleModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\EventProposalRequestModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Sources\ProposalsPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\Support\Proposals\FixtureEventProposalRequest;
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
        return ['articles', 'events', 'event_proposal_requests'];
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

        $event = EventModel::factory()->proposal(ProposalStatus::Approved)->create(['proposed_by' => $subject->userId()]);
        EventProposalRequestModel::query()->create([
            'event_id' => $event->id,
            'request_key' => FixtureEventProposalRequest::KEY,
            'requested_values' => ['capacity' => 20, 'waitlist' => true, 'mode' => 'members', 'note' => 'Escribidme a '.$person->email],
            'approved_values' => ['capacity' => 15, 'waitlist' => true, 'mode' => 'members', 'note' => 'Avisar a '.$person->email],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $registry = $this->app->make(EventProposalRequestRegistryInterface::class);
        $registry->clear();
        $registry->register(FixtureEventProposalRequest::class, 'fixture');
    }

    public function test_the_texts_of_a_request_go_and_what_was_asked_for_stays(): void
    {
        $row = $this->request(
            ['capacity' => 20, 'waitlist' => true, 'mode' => 'members', 'note' => 'Llamad al 600123456'],
            ['capacity' => 15, 'waitlist' => false, 'mode' => 'open', 'note' => 'Su teléfono es 600123456'],
        );

        $this->erase($row);

        $this->assertSame(['capacity' => 20, 'waitlist' => true, 'mode' => 'members', 'note' => null], $row->refresh()->requested_values);
        $this->assertSame(['capacity' => 15, 'waitlist' => false, 'mode' => 'open', 'note' => null], $row->approved_values);
    }

    public function test_whatever_is_not_recognised_counts_as_text(): void
    {
        $row = $this->request(['capacity' => '600123456', 'mode' => 600123456, 'waitlist' => 'Ana', 'gone' => 'Ana López', 'list' => ['Ana'], 'old' => 7, 'yes' => true]);

        $this->erase($row);

        $this->assertSame(['capacity' => null, 'mode' => null, 'waitlist' => null, 'gone' => null, 'list' => null, 'old' => null, 'yes' => true], $row->refresh()->requested_values);
        $this->assertNull($row->approved_values);
    }

    public function test_a_list_keeps_only_an_option_it_offers_or_an_id(): void
    {
        $gone = 'f3b1c1de-6f0b-4a51-9d0a-2f6a3a0c1b11';
        $row = $this->request(['mode' => 'Ana López 600123456'], ['mode' => 'members']);
        $withId = $this->request(['mode' => $gone]);

        $this->erase($row);
        $this->erase($withId);

        $this->assertSame(['mode' => null], $row->refresh()->requested_values);
        $this->assertSame(['mode' => 'members'], $row->approved_values);
        $this->assertSame(['mode' => $gone], $withId->refresh()->requested_values);
    }

    public function test_without_its_module_everything_but_a_yes_or_no_counts_as_text(): void
    {
        $row = $this->request(['capacity' => 20, 'waitlist' => true, 'mode' => 'members', 'note' => 'Llamad al 600123456']);
        $this->app->make(EventProposalRequestRegistryInterface::class)->clear();

        $this->erase($row);

        $this->assertSame(['capacity' => null, 'waitlist' => true, 'mode' => null, 'note' => null], $row->refresh()->requested_values);
    }

    public function test_the_request_of_somebody_else_is_not_touched(): void
    {
        $mine = $this->request(['note' => 'Mía']);
        $other = $this->request(['note' => 'De otra persona']);

        $this->erase($mine);

        $this->assertSame(['note' => 'De otra persona'], $other->refresh()->requested_values);
    }

    public function test_the_copy_holds_the_texts_by_the_label_of_their_field(): void
    {
        app()->setLocale('es');
        $row = $this->request(['capacity' => 20, 'note' => 'Con silla de ruedas'], ['capacity' => 20, 'note' => 'Reservado']);

        $export = $this->personalDataSource()->exportFor($this->proposerOf($row));

        $record = collect($export->records)->firstOrFail('title', 'Petición de una propuesta');
        $this->assertSame([
            'Título' => $this->eventOf($row)->title,
            'Petición' => 'Inscripciones',
            'Nota' => 'Con silla de ruedas',
            'Nota (al aprobar)' => 'Reservado',
        ], $record->fields);
        $this->assertSame([
            ['proposal_id' => $row->event_id, 'request' => 'Inscripciones', 'requested' => ['Nota' => 'Con silla de ruedas'], 'approved' => ['Nota' => 'Reservado']],
        ], $export->data['requests']);
    }

    public function test_the_copy_without_its_module_names_no_technical_key(): void
    {
        app()->setLocale('es');
        $row = $this->request(['space' => 'f3b1c1de-6f0b-4a51-9d0a-2f6a3a0c1b11', 'note' => 'Con silla de ruedas', 'other' => 'Y mesa']);
        $this->app->make(EventProposalRequestRegistryInterface::class)->clear();

        $export = $this->personalDataSource()->exportFor($this->proposerOf($row));

        $record = collect($export->records)->firstOrFail('title', 'Petición de una propuesta');
        $this->assertSame('Petición de una parte de la web que no está activa', $record->fields['Petición']);
        $this->assertSame('Con silla de ruedas, Y mesa', $record->fields['Texto']);
        $this->assertStringNotContainsString('fixture.', (string) json_encode($export->data));
        $this->assertStringNotContainsString('f3b1c1de', (string) json_encode($export->data));
    }

    public function test_the_command_empties_what_accounts_gone_before_had_written(): void
    {
        $anonymized = $this->request(['capacity' => 20, 'note' => 'Llamad al 600123456']);
        UserModel::query()->whereKey($this->eventOf($anonymized)->proposed_by)->update(['anonymized_at' => now(), 'deleted_at' => now()]);
        $deleted = $this->request(['note' => 'Llamad al 600123456']);
        EventModel::query()->whereKey($deleted->event_id)->update(['proposed_by' => null]);
        $active = $this->request(['note' => 'Sigo aquí']);

        $this->assertSame('Would empty: 2', $this->forgetTexts(dryRun: true));
        $this->assertSame(['note' => 'Llamad al 600123456'], $deleted->refresh()->requested_values);

        $this->assertSame('Emptied: 2', $this->forgetTexts());
        $this->assertSame(['capacity' => 20, 'note' => null], $anonymized->refresh()->requested_values);
        $this->assertSame(['note' => null], $deleted->refresh()->requested_values);
        $this->assertSame(['note' => 'Sigo aquí'], $active->refresh()->requested_values);

        $this->assertSame('Emptied: 0', $this->forgetTexts());
    }

    /**
     * @return array<string, array{bool, array<string, mixed>, string}>
     */
    public static function valuesNobodyCanTell(): array
    {
        return [
            'the request is not offered now' => [false, ['capacity' => 20, 'note' => 'Texto'], 'capacity, note'],
            'a field that is gone' => [true, ['gone' => 'Texto', 'note' => 'Texto'], 'gone'],
            'an option that is gone' => [true, ['mode' => 'old', 'note' => 'Texto'], 'mode'],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    #[DataProvider('valuesNobodyCanTell')]
    public function test_the_command_refuses_everything_while_a_value_cannot_be_told_apart(bool $offered, array $values, string $listed): void
    {
        $known = $this->goneRequest(['note' => 'Llamad al 600123456'], 'fixture.other');
        $row = $this->goneRequest($values);
        $registry = $this->app->make(EventProposalRequestRegistryInterface::class);
        if (! $offered) {
            $registry->clear();
        }

        foreach ([true, false] as $dryRun) {
            $output = $this->forgetTexts($dryRun, exitCode: 1, retired: ['fixture.other']);

            $this->assertStringContainsString(FixtureEventProposalRequest::KEY.': '.$listed, $output);
            $this->assertStringNotContainsString('Texto', $output);
            $this->assertStringNotContainsString('fixture.other', $output);
        }
        $this->assertSame($values, $row->refresh()->requested_values);
        $this->assertSame(['note' => 'Llamad al 600123456'], $known->refresh()->requested_values);

        $this->assertSame('Emptied: 2', $this->forgetTexts(retired: ['fixture.other', FixtureEventProposalRequest::KEY]));
        $this->assertSame(array_fill_keys(array_keys($values), null), $row->refresh()->requested_values);
    }

    public function test_the_command_does_not_mind_the_requests_of_accounts_that_are_still_there(): void
    {
        $row = $this->request(['capacity' => 20, 'note' => 'Sigo aquí']);
        $this->app->make(EventProposalRequestRegistryInterface::class)->clear();

        $this->assertSame('Emptied: 0', $this->forgetTexts());
        $this->assertSame(['capacity' => 20, 'note' => 'Sigo aquí'], $row->refresh()->requested_values);
    }

    /**
     * @param  array<string, mixed>  $requested
     */
    private function goneRequest(array $requested, string $key = FixtureEventProposalRequest::KEY): EventProposalRequestModel
    {
        $row = $this->request($requested);
        $row->update(['request_key' => $key]);
        EventModel::query()->whereKey($row->event_id)->update(['proposed_by' => null]);

        return $row;
    }

    /**
     * @param  array<string, mixed>  $requested
     * @param  array<string, mixed>|null  $approved
     */
    private function request(array $requested, ?array $approved = null): EventProposalRequestModel
    {
        return EventProposalRequestModel::query()->create([
            'event_id' => EventModel::factory()->proposal(ProposalStatus::Approved)->create()->id,
            'request_key' => FixtureEventProposalRequest::KEY,
            'requested_values' => $requested,
            'approved_values' => $approved,
        ]);
    }

    private function eventOf(EventProposalRequestModel $request): EventModel
    {
        return EventModel::query()->findOrFail($request->event_id);
    }

    private function proposerOf(EventProposalRequestModel $request): PersonalDataSubject
    {
        return PersonalDataSubject::forAccount((string) $this->eventOf($request)->proposed_by);
    }

    private function erase(EventProposalRequestModel $request): void
    {
        $this->personalDataSource()->eraseFor($this->proposerOf($request));
    }

    /**
     * @param  list<string>  $retired
     */
    private function forgetTexts(bool $dryRun = false, int $exitCode = 0, array $retired = []): string
    {
        $this->assertSame($exitCode, Artisan::call('proposals:forget-request-texts', ['--dry-run' => $dryRun, '--retired' => $retired]));

        return trim(Artisan::output());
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
