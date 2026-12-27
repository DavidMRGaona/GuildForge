<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Batches\RowsInBatches;
use App\Infrastructure\PersonalData\Sources\PrivateMessagesPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class PrivateMessagesPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(PrivateMessagesPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['messaging_entries', 'messaging_reports', 'messaging_preferences', 'messaging_blocks', 'messaging_restrictions'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $conversation = (string) Str::uuid();
        DB::table('messaging_conversations')->insert(['id' => $conversation, 'kind' => 'free', 'title' => 'Partida del sábado', 'created_at' => now(), 'updated_at' => now()]);
        $participant = (string) Str::uuid();
        DB::table('messaging_participants')->insert(['id' => $participant, 'conversation_id' => $conversation, 'kind' => 'account', 'user_id' => $subject->userId(), 'joined_at' => now()]);
        DB::table('messaging_entries')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $conversation, 'number' => 1, 'kind' => 'message', 'participant_id' => $participant, 'author_user_id' => $subject->userId(), 'body' => 'Soy '.$person->name().', mi teléfono es '.$person->phone, 'created_at' => now()]);
        DB::table('messaging_preferences')->insert(['user_id' => $subject->userId(), 'who_can_write' => 'association_members', 'created_at' => now(), 'updated_at' => now()]);
        $blocked = UserModel::factory()->create(['display_name' => 'Persona molesta']);
        DB::table('messaging_blocks')->insert(['blocker_user_id' => $subject->userId(), 'blocked_user_id' => $blocked->id, 'created_at' => now()]);
        DB::table('messaging_reports')->insert(['id' => (string) Str::uuid(), 'message_author_id' => $blocked->id, 'reporter_id' => $subject->userId(), 'reason' => 'harassment', 'note' => 'Llamadme al '.$person->phone, 'context' => json_encode([]), 'created_at' => now()]);
        DB::table('messaging_entries')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $conversation, 'number' => 2, 'kind' => 'message', 'participant_id' => $participant, 'author_user_id' => $subject->userId(), 'body' => null, 'hidden_at' => now(), 'hidden_reason' => 'Contiene el teléfono '.$person->phone, 'created_at' => now()]);
        DB::table('messaging_restrictions')->insert(['id' => (string) Str::uuid(), 'user_id' => $subject->userId(), 'until' => now()->addDays(7), 'reason' => 'Repite el teléfono '.$person->phone, 'for_person' => true, 'created_at' => now()]);
    }

    /** core#1093: more than fit in a batch, all of the same second, with the titles of their conversations */
    public function test_every_message_comes_once_however_many_there_are(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $conversations = [];
        foreach (['Primera', 'Segunda'] as $title) {
            $conversations[] = $id = (string) Str::uuid();
            DB::table('messaging_conversations')->insert(['id' => $id, 'kind' => 'free', 'title' => $title, 'created_at' => now(), 'updated_at' => now()]);
        }
        $rows = 2 * RowsInBatches::SIZE + 5;
        DB::table('messaging_entries')->insert(array_map(static fn (int $n): array => [
            'id' => (string) Str::uuid(), 'conversation_id' => $conversations[$n % 2], 'number' => $n, 'kind' => 'message', 'author_user_id' => $subject->userId(), 'body' => 'Mensaje '.$n, 'created_at' => '2026-01-01 10:00:00',
        ], range(1, $rows)));

        $batches = [...$this->app->make(PrivateMessagesPersonalDataSource::class)->exportInBatches($subject)];
        $export = $this->personalDataExportedFor($subject);

        $this->assertGreaterThan(2, count($batches));
        $this->assertLessThanOrEqual(RowsInBatches::SIZE, max(array_map(static fn (PersonalDataExportDTO $batch): int => count($batch->records), $batches)));
        $this->assertCount($rows, $export->records);
        $numbers = array_column($export->data['messages'], 'conversation_title', 'number');
        ksort($numbers);
        $this->assertSame(range(1, $rows), array_keys($numbers));
        $this->assertSame(['Segunda', 'Primera'], [$numbers[1], $numbers[2]]);
    }

    /** The shape of before: every key is there, with its empty value, unless there is nothing at all */
    public function test_the_json_keeps_its_shape_whatever_is_missing(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $this->assertSame([], $this->personalDataExportedFor($subject)->data);

        DB::table('messaging_preferences')->insert(['user_id' => $subject->userId(), 'who_can_write' => 'nobody', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(
            ['messages' => [], 'who_can_write' => 'nobody', 'blocks' => [], 'reports' => [], 'hidden_messages' => [], 'withdrawals' => []],
            $this->personalDataExportedFor($subject)->data,
        );

        $other = $this->personalDataAccountSubject(PersonalDataPerson::make());
        DB::table('messaging_restrictions')->insert(['id' => (string) Str::uuid(), 'user_id' => $other->userId(), 'until' => now()->addDays(7), 'reason' => 'x', 'for_person' => true, 'created_at' => now()]);
        $data = $this->personalDataExportedFor($other)->data;

        $this->assertSame(['messages', 'who_can_write', 'blocks', 'reports', 'hidden_messages', 'withdrawals'], array_keys($data));
        $this->assertNull($data['who_can_write']);
        $this->assertCount(1, $data['withdrawals']);
    }

    public function test_the_export_holds_what_the_moderation_decided_with_the_reasons_written_for_the_person(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);

        $data = $this->personalDataSource()->exportFor($subject)->data;

        $this->assertSame('Contiene el teléfono '.$person->phone, $data['hidden_messages'][0]['reason']);
        $this->assertSame('Repite el teléfono '.$person->phone, $data['withdrawals'][0]['reason']);
        $this->assertFalse($data['withdrawals'][0]['has_reason_not_told']);
    }

    /** Before core#1317 it was a note of the moderation, which may name whoever reported */
    public function test_a_reason_never_written_for_the_person_is_only_said_to_exist(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        DB::table('messaging_restrictions')->insert(['id' => (string) Str::uuid(), 'user_id' => $subject->userId(), 'until' => now()->addDays(7), 'reason' => 'Se ha quejado Luisa', 'created_at' => now()]);

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertNull($export->data['withdrawals'][0]['reason']);
        $this->assertTrue($export->data['withdrawals'][0]['has_reason_not_told']);
        $this->assertStringNotContainsString('Luisa', json_encode([$export->data, $export->records], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function test_the_export_holds_the_preference_the_blocks_and_the_reports(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);

        $data = $this->personalDataSource()->exportFor($subject)->data;

        $this->assertSame('association_members', $data['who_can_write']);
        $this->assertSame('Persona molesta', $data['blocks'][0]['public_name']);
        $this->assertSame('harassment', $data['reports'][0]['reason']);
        $this->assertArrayNotHasKey('resolution', $data['reports'][0], 'What the moderation decided is never told to whoever reported.');
        $this->assertArrayNotHasKey('context', $data['reports'][0], 'The copy holds other people\'s words.');
    }
}
