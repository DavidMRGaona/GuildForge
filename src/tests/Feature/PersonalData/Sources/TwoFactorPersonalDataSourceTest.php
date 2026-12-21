<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserTwoFactorModel;
use App\Infrastructure\PersonalData\Sources\TwoFactorPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class TwoFactorPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(TwoFactorPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['user_two_factor'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        UserTwoFactorModel::query()->create(['user_id' => $subject->userId(), 'secret' => 'JBSWY3DPEHPK3PXP', 'confirmed_at' => now(), 'recovery_codes' => [hash('sha256', 'abcde-fghij')]]);
    }

    public function test_the_secret_and_codes_are_never_handed_over(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);

        $export = (string) json_encode($this->personalDataSource()->exportFor($subject));

        $this->assertStringNotContainsString('JBSWY3DPEHPK3PXP', $export);
        $this->assertStringNotContainsString(hash('sha256', 'abcde-fghij'), $export);
    }
}
