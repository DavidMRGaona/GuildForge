<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Legal;

use App\Infrastructure\Legal\EmptyEntityLines;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EmptyEntityLinesTest extends TestCase
{
    #[Test]
    #[DataProvider('texts')]
    public function a_line_that_only_gives_an_empty_datum_goes_whole(string $html, string $expected): void
    {
        $this->assertSame($expected, (new EmptyEntityLines)->remove($html, ['{{telefono}}', '{{registro}}']));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function texts(): array
    {
        return [
            'in the middle' => [
                "<p>Correo electrónico: {{email}}<br>\nTeléfono: {{telefono}}<br>\nCIF/NIF: {{cif}}</p>",
                "<p>Correo electrónico: {{email}}<br>\nCIF/NIF: {{cif}}</p>",
            ],
            'at the end, two in a row' => [
                "<p>Correo electrónico: {{email}}<br>\nTeléfono: {{telefono}}<br>\nDatos registrales: {{registro}}</p>",
                '<p>Correo electrónico: {{email}}</p>',
            ],
            'at the start' => [
                '<p>Teléfono: {{telefono}}<br />Correo: {{email}}</p>',
                '<p>Correo: {{email}}</p>',
            ],
            'the label in bold and an attribute on the paragraph' => [
                '<p style="text-align: start"><strong>Teléfono:</strong> {{telefono}}</p><p>Sigue</p>',
                '<p>Sigue</p>',
            ],
            'a list item' => [
                '<ul><li>Correo: {{email}}</li><li><p>Teléfono: {{telefono}}</p></li></ul>',
                '<ul><li>Correo: {{email}}</li></ul>',
            ],
            'a table row' => [
                '<table><tbody><tr><td>Teléfono</td><td>{{telefono}}</td></tr><tr><td>Correo</td><td>{{email}}</td></tr></tbody></table>',
                '<table><tbody><tr><td>Correo</td><td>{{email}}</td></tr></tbody></table>',
            ],
            'several data on one line: only the empty one goes, with its separator' => [
                '<p>Datos de contacto: {{email}} | {{telefono}}<br>Datos registrales: {{registro}}</p>',
                '<p>Datos de contacto: {{email}}</p>',
            ],
            'several data on one line, the empty one first' => [
                '<p>Datos de contacto: {{telefono}} | {{email}}</p>',
                '<p>Datos de contacto: {{email}}</p>',
            ],
            'several data on one line, the empty one in the middle and in bold' => [
                '<p>Contacto: {{email}}, <strong>{{telefono}}</strong>, {{direccion}}</p>',
                '<p>Contacto: {{email}}, {{direccion}}</p>',
            ],
            'several data on one line, all empty' => [
                '<p>Contacto: {{telefono}} / {{registro}}</p><p>Sigue</p>',
                '<p>Sigue</p>',
            ],
            'a link around the datum' => [
                '<p>Correo: {{email}}<br><a href="tel:{{telefono}}">{{telefono}}</a></p>',
                '<p>Correo: {{email}}</p>',
            ],
            'bold opened before the line and closed in it' => [
                '<p><strong>Correo: {{email}}<br>Teléfono: {{telefono}}</strong></p>',
                '<p><strong>Correo: {{email}}</strong></p>',
            ],
            'a sentence is never removed' => [
                '<p>Puede llamarnos al {{telefono}} de lunes a viernes. Le atenderemos.</p>',
                '<p>Puede llamarnos al {{telefono}} de lunes a viernes. Le atenderemos.</p>',
            ],
            'what is not empty stays as it was written' => [
                '<p>Titular: {{nombre}}</p><p></p><p>CIF: {{cif}}<br><br>Fin</p>',
                '<p>Titular: {{nombre}}</p><p></p><p>CIF: {{cif}}<br><br>Fin</p>',
            ],
        ];
    }

    #[Test]
    public function with_nothing_empty_the_text_is_returned_untouched(): void
    {
        $html = "<p>Teléfono: {{telefono}}<br>\n</p>";

        $this->assertSame($html, (new EmptyEntityLines)->remove($html, []));
    }
}
