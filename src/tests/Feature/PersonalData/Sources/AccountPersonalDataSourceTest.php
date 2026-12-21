<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\Sources\AccountPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class AccountPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(AccountPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['users'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        // The account the subject comes with is all this source keeps
        $this->assertTrue($subject->isAccount());
    }

    public function test_the_picture_is_deleted_only_once_the_erasure_commits(): void
    {
        Storage::fake('images');
        Storage::disk('images')->put('avatars/ana.jpg', 'image');
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        UserModel::query()->whereKey($subject->userId())->update(['avatar_public_id' => 'avatars/ana.jpg']);

        try {
            DB::transaction(function () use ($subject): void {
                $this->personalDataSource()->eraseFor($subject);

                throw new RuntimeException('a later source failed');
            });
        } catch (RuntimeException) {
            // Rolled back
        }

        Storage::disk('images')->assertExists('avatars/ana.jpg');
        $this->assertSame('avatars/ana.jpg', UserModel::query()->whereKey($subject->userId())->value('avatar_public_id'));

        DB::transaction(fn (): mixed => $this->personalDataSource()->eraseFor($subject));

        Storage::disk('images')->assertMissing('avatars/ana.jpg');
        $this->assertNull(UserModel::query()->whereKey($subject->userId())->value('avatar_public_id'));
    }
}
