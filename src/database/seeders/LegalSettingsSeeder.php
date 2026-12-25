<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Infrastructure\Legal\PrivacyPolicyTemplate;
use App\Infrastructure\Legal\PrivacyPolicyTemplateService;
use App\Infrastructure\Legal\Templates\CookiePolicyTemplate;
use App\Infrastructure\Legal\Templates\LegalNoticeTemplate;
use App\Infrastructure\Legal\Templates\TermsTemplate;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use Illuminate\Database\Seeder;

final class LegalSettingsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $settings = [
            'legal_entity_name' => 'GuildForge',
            'legal_entity_cif' => 'G00000000',
            'legal_entity_address' => 'Calle Ejemplo, 1, 28001 Madrid',
            'legal_entity_email' => 'contacto@guildforge.es',
            'legal_entity_phone' => '+34 600 000 000',
            'legal_entity_dpo_email' => 'privacidad@guildforge.es',
            'legal_entity_registry' => 'Inscrita en el Registro de Asociaciones de Ejemplo con el número 000000',
            'legal_entity_domain' => 'www.guildforge.es',
            'legal_privacy_published' => '1',
            'legal_privacy_content' => PrivacyPolicyTemplate::content(),
            'legal_notice_published' => '1',
            'legal_notice_content' => LegalNoticeTemplate::content(),
            'legal_cookies_published' => '1',
            'legal_cookies_content' => CookiePolicyTemplate::content(),
            'legal_terms_published' => '1',
            'legal_terms_content' => TermsTemplate::content(),
        ];

        // A site's texts are its own: a row that exists is never overwritten, so seeding again on a
        // site that already edited them (or on one that has not changed them yet) cannot replace them
        foreach ($settings as $key => $value) {
            $setting = SettingModel::firstOrCreate(
                ['key' => $key],
                ['value' => $value]
            );

            // The privacy text just written is the template of this version
            if ($key === PrivacyPolicyTemplateService::CONTENT_KEY && $setting->wasRecentlyCreated) {
                SettingModel::firstOrCreate(
                    ['key' => PrivacyPolicyTemplateService::VERSION_KEY],
                    ['value' => (string) PrivacyPolicyTemplate::VERSION]
                );
            }
        }
    }
}
