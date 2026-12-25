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
            // What the association wrote by hand is never lost (review of core#1310)
            'an address written by hand and an empty telephone' => [
                '<p>Correo: info@asociacion.org, teléfono: {{telefono}}</p>',
                '<p>Correo: info@asociacion.org</p>',
            ],
            'an address written by hand after a bar' => [
                '<p>Contacto: info@asociacion.org | {{telefono}}</p>',
                '<p>Contacto: info@asociacion.org</p>',
            ],
            'an address written by hand before a bar' => [
                '<p>Contacto: {{telefono}} | info@asociacion.org</p>',
                '<p>Contacto: info@asociacion.org</p>',
            ],
            'somebody named by hand' => [
                '<p>Delegada de datos: Ana Pérez, tel. {{telefono}}</p>',
                '<p>Delegada de datos: Ana Pérez</p>',
            ],
            'a number written by hand' => [
                '<p>CIF: G12345678, registro: {{registro}}</p>',
                '<p>CIF: G12345678</p>',
            ],
            'a street in a list item' => [
                '<ul><li>Calle Mayor 1, 28001 Madrid - {{telefono}}</li></ul>',
                '<ul><li>Calle Mayor 1, 28001 Madrid</li></ul>',
            ],
            'list items as the editor of the panel saves them' => [
                '<ul><li><p>Calle Mayor 1, 28001 Madrid - {{telefono}}</p></li><li><p>Teléfono: {{telefono}}</p></li><li><p>Correo: {{email}}</p></li></ul>',
                '<ul><li><p>Calle Mayor 1, 28001 Madrid</p></li><li><p>Correo: {{email}}</p></li></ul>',
            ],
            'the labels in bold' => [
                '<p><strong>Correo:</strong> info@asociacion.org, <strong>teléfono:</strong> {{telefono}}</p>',
                '<p><strong>Correo:</strong> info@asociacion.org</p>',
            ],
            'bold that closes with the datum that goes' => [
                '<p><strong>Correo: info@asociacion.org, teléfono: {{telefono}}</strong></p>',
                '<p><strong>Correo: info@asociacion.org</strong></p>',
            ],
            'a label that is not of the list keeps its line' => [
                '<p>Horario de la secretaría: {{telefono}}</p>',
                '<p>Horario de la secretaría: {{telefono}}</p>',
            ],
            'a label with a bar inside is one word' => [
                '<p>Asociación Dados. CIF/NIF: {{telefono}}</p>',
                '<p>Asociación Dados. CIF/NIF: {{telefono}}</p>',
            ],
            'each datum with its label, the first one empty' => [
                '<p>Teléfono: {{telefono}} | Correo: info@asociacion.org</p>',
                '<p>Correo: info@asociacion.org</p>',
            ],
            'each datum with its label, all empty' => [
                '<p>Teléfono: {{telefono}} | Registro: {{registro}}</p><p>Sigue</p>',
                '<p>Sigue</p>',
            ],
            'the last of the data a sentence gives' => [
                '<p>Escriba a {{email}} o {{telefono}}.</p>',
                '<p>Escriba a {{email}}.</p>',
            ],
            'an alternative in the middle of a sentence' => [
                '<p>Llame al {{telefono}} o escriba a {{email}}.</p>',
                '<p>Llame al {{telefono}} o escriba a {{email}}.</p>',
            ],
            'a row with another datum' => [
                '<table><tbody><tr><td>{{email}}</td><td>{{telefono}}</td></tr></tbody></table>',
                '<table><tbody><tr><td>{{email}}</td><td>{{telefono}}</td></tr></tbody></table>',
            ],
            'a row with something written by hand' => [
                '<table><tbody><tr><td>Sede: Calle Mayor 1, Madrid</td><td>{{telefono}}</td></tr></tbody></table>',
                '<table><tbody><tr><td>Sede: Calle Mayor 1, Madrid</td><td>{{telefono}}</td></tr></tbody></table>',
            ],
            'a row with nothing but empty data' => [
                '<table><tbody><tr><td>{{registro}}</td><td>{{telefono}}</td></tr><tr><td>CIF</td><td>{{cif}}</td></tr></tbody></table>',
                '<table><tbody><tr><td>CIF</td><td>{{cif}}</td></tr></tbody></table>',
            ],
            'rows as the editor of the panel saves them' => [
                '<table><tbody><tr><td><p>Teléfono</p></td><td><p>{{telefono}}</p></td></tr><tr><td><p>CIF</p></td><td><p>{{cif}}</p></td></tr></tbody></table>',
                '<table><tbody><tr><td><p>CIF</p></td><td><p>{{cif}}</p></td></tr></tbody></table>',
            ],
            'an image on the line of the datum' => [
                '<p><img src="https://example.org/logo.png" alt="Logo"> Teléfono: {{telefono}}</p>',
                '<p><img src="https://example.org/logo.png" alt="Logo"> </p>',
            ],
            'an image right before a datum of a list' => [
                '<p>Correo: info@asociacion.org | <img src="a.png">{{telefono}}</p>',
                '<p>Correo: info@asociacion.org | <img src="a.png">{{telefono}}</p>',
            ],
            'a video on the line of the datum' => [
                '<div><video src="a.mp4"></video>{{telefono}}</div>',
                '<div><video src="a.mp4"></video></div>',
            ],
            'an image alone in the item of the datum' => [
                '<ul><li><img src="a.png"><p>Teléfono: {{telefono}}</p></li></ul>',
                '<ul><li><img src="a.png"></li></ul>',
            ],
            'a row with an image' => [
                '<table><tbody><tr><td><img src="a.png"></td><td>{{telefono}}</td></tr></tbody></table>',
                '<table><tbody><tr><td><img src="a.png"></td><td>{{telefono}}</td></tr></tbody></table>',
            ],
            'a label never names the datum of another' => [
                '<p>Teléfono: {{telefono}} | info@asociacion.org</p>',
                '<p>info@asociacion.org</p>',
            ],
            'nor after a comma' => [
                '<p><strong>Teléfono:</strong> {{telefono}}, info@asociacion.org</p>',
                '<p>info@asociacion.org</p>',
            ],
            'a label of the whole line stays, also before a comma' => [
                '<p>Datos de contacto: {{telefono}}, info@asociacion.org</p>',
                '<p>Datos de contacto: info@asociacion.org</p>',
            ],
            'a full stop after the datum' => [
                '<p>Teléfono: {{telefono}}.</p><p>Tel. {{telefono}}.</p><p>Sigue</p>',
                '<p>Sigue</p>',
            ],
            'what is not empty stays as it was written' => [
                '<p>Titular: {{nombre}}</p><p></p><p>CIF: {{cif}}<br><br>Fin</p>',
                '<p>Titular: {{nombre}}</p><p></p><p>CIF: {{cif}}<br><br>Fin</p>',
            ],
        ];
    }

    #[Test]
    public function a_sentence_that_asks_to_write_keeps_its_place_for_the_fallback(): void
    {
        $sentence = '<p>Para ejercer sus derechos, escriba a {{email}}.</p>';

        $this->assertSame($sentence, (new EmptyEntityLines)->remove($sentence.'<p>Correo electrónico: {{email}}</p>', ['{{email}}']));
    }

    #[Test]
    public function with_nothing_empty_the_text_is_returned_untouched(): void
    {
        $html = "<p>Teléfono: {{telefono}}<br>\n</p>";

        $this->assertSame($html, (new EmptyEntityLines)->remove($html, []));
    }
}
