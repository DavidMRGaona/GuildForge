<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Sources;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\PersonalData\Sources\WebPushPersonalDataSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceContractTests;
use Tests\TestCase;

final class WebPushPersonalDataSourceTest extends TestCase
{
    use PersonalDataSourceContractTests;
    use RefreshDatabase;

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(WebPushPersonalDataSource::class);
    }

    protected function personalDataSourceOwner(): string
    {
        return 'core';
    }

    protected function personalDataTables(): array
    {
        return ['web_push_subscriptions', 'user_web_push_preferences'];
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/'.Str::random(20);
        DB::table('web_push_subscriptions')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) $subject->userId(), 'endpoint' => $endpoint, 'endpoint_hash' => hash('sha256', $endpoint), 'p256dh' => 'key', 'auth' => 'auth', 'browser' => 'firefox', 'platform' => 'linux', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('user_web_push_preferences')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) $subject->userId(), 'category' => 'core.messages', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_the_endpoint_and_keys_are_never_handed_over(): void
    {
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);

        $export = json_encode($this->personalDataSource()->exportFor($subject));

        $this->assertStringNotContainsString('fcm.googleapis.com', (string) $export);
        $this->assertStringNotContainsString('p256dh', (string) $export);
    }

    public function test_browsers_systems_and_kinds_of_notice_have_names(): void
    {
        app()->setLocale('es');
        $person = PersonalDataPerson::make();
        $subject = $this->personalDataAccountSubject($person);
        $this->seedPersonalData($subject, $person);
        DB::table('web_push_subscriptions')->update(['browser' => 'samsung', 'platform' => 'ios']);

        $records = $this->personalDataSource()->exportFor($subject)->records;

        $this->assertSame('Samsung Internet', $records[0]->fields['Navegador']);
        $this->assertSame('iPhone o iPad', $records[0]->fields['Sistema']);
        $this->assertSame(__('mail.preferences.categories.messages.label'), $records[1]->fields['Tipos de aviso']);

        // One this version does not know
        DB::table('web_push_subscriptions')->update(['browser' => 'netscape', 'platform' => 'beos']);
        $fields = $this->personalDataSource()->exportFor($subject)->records[0]->fields;
        $this->assertSame(['Otro navegador', 'Otro sistema'], [$fields['Navegador'], $fields['Sistema']]);
    }
}
