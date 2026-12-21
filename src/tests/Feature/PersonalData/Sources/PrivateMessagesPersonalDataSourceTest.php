<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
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
        return ['messaging_entries'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $conversation = (string) Str::uuid();
        DB::table('messaging_conversations')->insert(['id' => $conversation, 'kind' => 'free', 'title' => 'Partida del sábado', 'created_at' => now(), 'updated_at' => now()]);
        $participant = (string) Str::uuid();
        DB::table('messaging_participants')->insert(['id' => $participant, 'conversation_id' => $conversation, 'kind' => 'account', 'user_id' => $subject->userId(), 'joined_at' => now()]);
        DB::table('messaging_entries')->insert(['id' => (string) Str::uuid(), 'conversation_id' => $conversation, 'number' => 1, 'kind' => 'message', 'participant_id' => $participant, 'author_user_id' => $subject->userId(), 'body' => 'Soy '.$person->name().', mi teléfono es '.$person->phone, 'created_at' => now()]);
    }
}
