<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Sources\RoleHistoryPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class RoleHistoryPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(RoleHistoryPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['role_audit_log'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $this->entry('editor', 'assigned', $subject->userId(), (string) UserModel::factory()->create()->id);
    }

    public function test_it_tells_which_roles_and_since_when_never_who_gave_them(): void
    {
        app()->setLocale('es');
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $admin = UserModel::factory()->create(['name' => 'quien.administra', 'display_name' => 'Quien administra']);
        $editor = RoleModel::query()->updateOrCreate(['name' => 'editor'], ['display_name' => 'Edición']);
        $this->entry('editor', 'assigned', $subject->userId(), (string) $admin->id, '2026-03-01 10:00:00', (string) $editor->id);
        $this->entry('junta', 'assigned', $subject->userId(), (string) $admin->id, '2026-04-01 10:00:00');
        $this->entry('junta', 'removed', $subject->userId(), (string) $admin->id, '2026-05-01 10:00:00');
        $this->entry('junta', 'assigned', (string) UserModel::factory()->create()->id, (string) $admin->id, '2026-06-01 10:00:00');

        $export = $this->personalDataSource()->exportFor($subject);

        $this->assertSame([['editor', 'assigned'], ['junta', 'assigned'], ['junta', 'removed']], array_map(static fn (array $role): array => [$role['role'], $role['event']], $export->data['roles']));
        $this->assertStringStartsWith('2026-03-01', (string) $export->data['roles'][0]['at']);
        $this->assertSame([], $export->data['performed']);
        $this->assertCount(3, $export->records);
        $this->assertSame(['Edición', 'Lo recibiste'], array_slice(array_values($export->records[0]->fields), 0, 2));

        $everything = (string) json_encode($export);
        $this->assertStringNotContainsString((string) $admin->id, $everything);
        $this->assertStringNotContainsStringIgnoringCase('quien', $everything);
    }

    /** Given before the history started, by hand, or explained by an entry that says it was taken */
    public function test_a_role_held_that_no_entry_explains_is_told_with_the_day_it_was_given(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $role = RoleModel::query()->create(['name' => 'tesoreria', 'display_name' => 'Tesorería']);
        DB::table('user_role')->insert(['user_id' => $subject->userId(), 'role_id' => $role->id, 'created_at' => '2025-02-01 10:00:00', 'updated_at' => '2025-02-01 10:00:00']);

        $told = fn (): array => array_values(array_filter($this->personalDataSource()->exportFor($subject)->data['roles'], static fn (array $entry): bool => $entry['role'] === 'tesoreria'));

        $this->assertSame(['held'], array_column($told(), 'event'));
        $this->assertStringStartsWith('2025-02-01', (string) $told()[0]['at']);

        $this->entry('tesoreria', 'assigned', $subject->userId(), null, '2025-02-01 10:00:00', (string) $role->id);
        $this->assertSame(['assigned'], array_column($told(), 'event'));
    }

    public function test_whoever_manages_roles_gets_their_changes_never_on_whose_account(): void
    {
        $actor = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $target = UserModel::factory()->create(['name' => 'otra.persona', 'display_name' => 'Otra persona']);
        $this->entry('editor', 'assigned', (string) $target->id, $actor->userId());
        $this->entry('editor', 'role_updated', null, $actor->userId());

        $export = $this->personalDataSource()->exportFor($actor);

        $this->assertSame(['assigned', 'role_updated'], array_column($export->data['performed'], 'event'));
        $this->assertStringNotContainsString((string) $target->id, (string) json_encode($export));
        $this->assertStringNotContainsString('personal_data.sources', (string) json_encode($export), 'Every event has its words.');
    }

    public function test_the_log_stays_when_the_person_is_erased(): void
    {
        $subject = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $this->entry('editor', 'assigned', $subject->userId(), null);

        $erasure = DB::transaction(fn () => $this->personalDataSource()->eraseFor($subject));

        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $erasure->outcome);
        $this->assertDatabaseHas('role_audit_log', ['user_id' => $subject->userId()]);
    }

    private function entry(string $role, string $event, ?string $userId, ?string $actorId, string $at = '2026-01-01 10:00:00', ?string $roleId = null): void
    {
        DB::table('role_audit_log')->insert(['id' => (string) Str::uuid7(), 'user_id' => $userId, 'role_id' => $roleId, 'role_name' => $role, 'event' => $event, 'actor_id' => $actorId, 'source' => 'panel', 'created_at' => $at]);
    }
}
