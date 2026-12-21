<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Sources\SiteNotificationsPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class SiteNotificationsPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(SiteNotificationsPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['site_notifications', 'user_site_notification_preferences', 'user_site_notification_seen'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $userId = (string) $subject->userId();
        $this->notice($userId, 'Bienvenida, '.$person->name(), null);
        // A notice somebody else got because of the person names them too
        $this->notice((string) UserModel::factory()->create()->id, $person->name().' te ha escrito', $userId);
        DB::table('user_site_notification_preferences')->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'category' => 'core.messages', 'enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_site_notification_seen')->insert(['user_id' => $userId, 'seen_key' => 1]);
    }

    private function notice(string $userId, string $title, ?string $actorId): void
    {
        DB::table('site_notifications')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'category' => 'core.messages',
            'title' => $title,
            'url' => '/mensajes',
            'actor_ids' => $actorId === null ? null : json_encode([$actorId]),
            'notified_at' => now(),
            'sort_key' => random_int(1, PHP_INT_MAX),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_each_category_shows_the_name_the_profile_gives_it(): void
    {
        app()->setLocale('es');
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);

        $records = $this->personalDataSource()->exportFor($subject)->records;

        $this->assertSame([__('mail.preferences.categories.messages.label') => 'No'], array_last($records)?->fields);
    }
}
