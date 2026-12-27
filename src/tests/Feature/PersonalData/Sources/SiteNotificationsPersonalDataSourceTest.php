<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Batches\RowsInBatches;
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
        return ['site_notifications', 'site_notification_people', 'user_site_notification_preferences', 'user_site_notification_seen'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $userId = (string) $subject->userId();
        $this->notice($userId, 'Bienvenida, '.$person->name(), null);
        // A notice somebody else got because of the person names them too
        $this->notice((string) UserModel::factory()->create()->id, $person->name().' te ha escrito', $userId);
        // And so does one caused by another person that says whom it names (core#1152)
        $naming = $this->notice((string) UserModel::factory()->create()->id, 'Gana '.$person->name(), null);
        DB::table('site_notification_people')->insert(['site_notification_id' => $naming, 'reference' => PersonReference::account($userId)->value()]);
        DB::table('user_site_notification_preferences')->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'category' => 'core.messages', 'enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_site_notification_seen')->insert(['user_id' => $userId, 'seen_key' => 1]);
    }

    private function notice(string $userId, string $title, ?string $actorId): string
    {
        $id = (string) Str::uuid();
        DB::table('site_notifications')->insert([
            'id' => $id,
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

        return $id;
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

    /** The body may quote what somebody else wrote (a reply in the forum) */
    public function test_the_text_of_a_notice_is_never_handed_over(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);
        DB::table('site_notifications')->update(['body' => 'Palabras de otra persona', 'read_at' => now()]);

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertStringNotContainsString('Palabras de otra persona', (string) json_encode([$export->data, $export->records], JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('body', $export->data['notices'][0]);
        $this->assertCount(3, $export->records[0]->fields, 'Title, date and whether it was read.');
    }

    /** core#1093: more than fit in a batch, all of the same second, and the shape of before */
    public function test_every_notice_comes_once_however_many_there_are(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $this->assertSame([], $this->personalDataExportedFor($subject)->data);
        $rows = RowsInBatches::SIZE + 5;
        DB::table('site_notifications')->insert(array_map(static fn (int $n): array => ['id' => (string) Str::uuid(), 'user_id' => $subject->userId(), 'category' => 'core.messages', 'title' => 'Aviso '.$n, 'url' => '/avisos', 'notified_at' => '2026-01-01 10:00:00', 'sort_key' => $n, 'created_at' => now(), 'updated_at' => now()], range(1, $rows)));

        $export = $this->personalDataExportedFor($subject);

        $this->assertSame(['notices', 'preferences'], array_keys($export->data));
        $this->assertSame([], $export->data['preferences']);
        $this->assertCount($rows, array_unique(array_column($export->data['notices'], 'title')));
        $this->assertCount($rows, $export->records);
    }

    /** A group takes its next notice while the copy is being made, which moves its date */
    public function test_a_notice_that_moves_meanwhile_comes_only_once(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $rows = 2 * RowsInBatches::SIZE + 5;
        DB::table('site_notifications')->insert(array_map(static fn (int $n): array => ['id' => (string) Str::uuid(), 'user_id' => $subject->userId(), 'category' => 'core.messages', 'title' => 'Aviso '.$n, 'url' => '/avisos', 'notified_at' => '2026-01-01 10:00:00', 'sort_key' => $n, 'created_at' => now()->subYear()->addSeconds($n), 'updated_at' => now()], range(1, $rows)));
        $titles = [];

        foreach ($this->app->make(SiteNotificationsPersonalDataSource::class)->exportInBatches($subject) as $batch) {
            array_push($titles, ...array_column($batch->data['notices'] ?? [], 'title'));
            DB::table('site_notifications')->where('title', 'Aviso 1')->update(['notified_at' => now()]);
        }

        $this->assertCount($rows, $titles);
        $this->assertCount($rows, array_unique($titles));
    }
}
