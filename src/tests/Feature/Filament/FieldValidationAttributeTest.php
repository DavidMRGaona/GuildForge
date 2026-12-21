<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\HtmlString;
use Tests\TestCase;

/**
 * Validation messages name a field by its label in lower case, but an acronym keeps its capitals:
 * «El campo URL externa…», never «uRL externa» (core#1034).
 */
final class FieldValidationAttributeTest extends TestCase
{
    public function test_a_label_loses_its_first_capital(): void
    {
        $this->assertSame('título', TextInput::make('title')->label('Título')->getValidationAttribute());
    }

    public function test_a_label_starting_with_an_acronym_keeps_it(): void
    {
        $this->assertSame('URL externa', TextInput::make('url')->label('URL externa')->getValidationAttribute());
        $this->assertSame('ID del chat', Select::make('chat')->label('ID del chat')->getValidationAttribute());
    }

    public function test_an_htmlable_label_is_read_as_text(): void
    {
        $field = TextInput::make('url')->label(new HtmlString('<strong>URL</strong> externa'));

        $this->assertSame('URL externa', $field->getValidationAttribute());
    }

    public function test_a_field_naming_its_own_validation_attribute_keeps_it(): void
    {
        $field = TextInput::make('url')->label('URL externa')->validationAttribute('dirección');

        $this->assertSame('dirección', $field->getValidationAttribute());
    }
}
