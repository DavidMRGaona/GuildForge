<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * The labels every legal page can hold that stand for a datum of the association (core#1306): the
 * panel's table of labels lists them, and a test keeps this list equal to what the public page fills in.
 */
enum LegalEntityLabel: string
{
    case Name = 'nombre';
    case TaxId = 'cif';
    case Address = 'direccion';
    case Email = 'email';
    case Phone = 'telefono';
    case DataProtectionEmail = 'email_dpo';
    case Registry = 'registro';
    case Domain = 'dominio';

    public function token(): string
    {
        return '{{'.$this->value.'}}';
    }

    /**
     * The setting the datum is written in, on «Páginas legales → Datos de la asociación».
     */
    public function settingKey(): string
    {
        return match ($this) {
            self::Name => 'legal_entity_name',
            self::TaxId => 'legal_entity_cif',
            self::Address => 'legal_entity_address',
            self::Email => 'legal_entity_email',
            self::Phone => 'legal_entity_phone',
            self::DataProtectionEmail => 'legal_entity_dpo_email',
            self::Registry => 'legal_entity_registry',
            self::Domain => 'legal_entity_domain',
        };
    }
}
