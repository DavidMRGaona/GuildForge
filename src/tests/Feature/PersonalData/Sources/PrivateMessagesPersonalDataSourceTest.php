<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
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
        return ['messaging_entries', 'messaging_reports', 'messaging_preferences', 'messaging_blocks'];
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
