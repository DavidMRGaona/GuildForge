<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Sources\ImpersonationsPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class ImpersonationsPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(ImpersonationsPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['impersonation_log'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        DB::table('impersonation_log')->insert(['id' => (string) Str::uuid(), 'impersonator_id' => (string) UserModel::factory()->create()->id, 'target_id' => $subject->userId(), 'mode' => 'read_only', 'started_at' => now()->subHour(), 'ended_at' => now(), 'ended_reason' => 'stopped', 'ip' => '203.0.113.7', 'user_agent' => 'Firefox']);
    }

    public function test_who_impersonated_is_never_handed_over(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);

        $export = (string) json_encode($this->personalDataSource()->exportFor($subject));

        $this->assertStringNotContainsString('203.0.113.7', $export);
        $this->assertStringNotContainsString('Firefox', $export);
        $this->assertStringNotContainsString('impersonator', $export);
    }

    public function test_an_administrator_gets_their_own_and_loses_address_and_browser(): void
    {
        $admin = $this->personalDataAccountSubject(PersonalDataPerson::make());
        $target = UserModel::factory()->create(['display_name' => 'Persona impersonada']);
        DB::table('impersonation_log')->insert(['id' => (string) Str::uuid(), 'impersonator_id' => $admin->userId(), 'target_id' => $target->id, 'mode' => 'simulate', 'started_at' => now()->subHour(), 'ip' => '198.51.100.4', 'user_agent' => 'Safari']);

        $export = $this->personalDataSource()->exportFor($admin);
        $this->assertSame('198.51.100.4', $export->data['performed'][0]['ip']);
        $this->assertStringNotContainsString((string) $target->id, (string) json_encode($export), 'Never whom.');

        DB::transaction(fn (): mixed => $this->personalDataSource()->eraseFor($admin));

        $this->assertDatabaseHas('impersonation_log', ['impersonator_id' => $admin->userId(), 'ip' => null, 'user_agent' => null]);
    }
}
