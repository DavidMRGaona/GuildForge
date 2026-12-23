<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Sources\MailPreferencesPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class MailPreferencesPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(MailPreferencesPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['user_mail_preferences', 'user_mail_pauses', 'user_mail_digest_items', 'user_mail_digest_item_people'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $userId = (string) $subject->userId();
        DB::table('user_mail_preferences')->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'category' => 'core.account', 'enabled' => false, 'digest' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_mail_pauses')->insert(['user_id' => $userId, 'paused_until' => now()->addWeek(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_mail_digest_items')->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'category' => 'core.messages', 'line' => 'Aviso para '.$person->name(), 'created_at' => now()]);
        // A line of somebody else's digest that names the person
        DB::table('user_mail_digest_items')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) UserModel::factory()->create()->id, 'category' => 'core.messages', 'line' => $person->name().' te ha escrito', 'actor_id' => $userId, 'created_at' => now()]);
        // And one caused by another person that says whom it names (core#1152)
        $naming = (string) Str::uuid();
        DB::table('user_mail_digest_items')->insert(['id' => $naming, 'user_id' => (string) UserModel::factory()->create()->id, 'category' => 'core.messages', 'line' => 'Gana '.$person->name(), 'created_at' => now()]);
        DB::table('user_mail_digest_item_people')->insert(['user_mail_digest_item_id' => $naming, 'reference' => PersonReference::account($userId)->value()]);
    }

    public function test_each_category_shows_the_name_the_profile_gives_it_and_a_gone_one_its_key(): void
    {
        app()->setLocale('es');
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        foreach (['core.event-changes', 'old-module.news'] as $category) {
            DB::table('user_mail_preferences')->insert(['id' => (string) Str::uuid(), 'user_id' => $subject->userId(), 'category' => $category, 'enabled' => true, 'digest' => false, 'created_at' => now(), 'updated_at' => now()]);
        }

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertSame([__('mail.preferences.categories.event_changes.label') => 'Sí', 'old-module.news' => 'Sí'], $export->records[0]->fields);
        $this->assertSame(['core.event-changes', 'old-module.news'], array_column($export->data['preferences'], 'category'), 'The JSON keeps the keys.');
    }

    /** It may lead to what somebody else wrote, like the address of a notice */
    public function test_a_line_waiting_for_the_digest_goes_without_its_address(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        DB::table('user_mail_digest_items')->insert(['id' => (string) Str::uuid(), 'user_id' => $subject->userId(), 'category' => 'core.messages', 'line' => 'Tienes un aviso', 'url' => 'https://example.com/hilo-secreto', 'created_at' => now()]);

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertStringNotContainsString('hilo-secreto', (string) json_encode($export));
        $this->assertSame(['category', 'line', 'created_at'], array_keys($export->data['digest'][0]));
    }

    public function test_a_pause_without_an_end_says_so(): void
    {
        app()->setLocale('es');
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        DB::table('user_mail_pauses')->insert(['user_id' => $subject->userId(), 'paused_until' => null, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(['Hasta' => 'Hasta que los reanudes'], $this->personalDataSource()->exportFor($subject)->records[0]->fields);
    }
}
