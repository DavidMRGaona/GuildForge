<?php

declare(strict_types=1);

namespace Tests\Feature\PersonalData\Exports;

use App\Application\PersonalData\DTOs\PersonalDataArchiveDTO;
use App\Application\PersonalData\DTOs\PersonalDataAttachmentDTO;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\PersonalData\Services\PersonalDataArchiveBuilderInterface;
use App\Domain\PersonalData\Exceptions\PersonalDataArchiveException;
use App\Domain\PersonalData\Exports\DataExportRules;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Closure;
use DOMDocument;
use DOMNode;
use DOMXPath;
use Generator;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Tests\Support\PersonalData\FakeBatchPersonalDataSource;
use Tests\Support\PersonalData\FakePersonalDataSource;
use Tests\Support\PersonalData\OffersPersonalDataSources;
use Tests\TestCase;
use ZipArchive;

/**
 * The ZIP itself (core#1058): what it holds, that it stands alone and draws people's words as text,
 * and that nothing is left behind when it cannot be whole.
 */
final class PersonalDataArchiveBuilderTest extends TestCase
{
    use LazilyRefreshDatabase;
    use OffersPersonalDataSources;

    private const string HOSTILE = '<script>alert(1)</script><img src=x onerror=alert(2)>"\'&';

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        $this->folder = storage_path('framework/testing/archives-'.Str::random(12));
        File::makeDirectory($this->folder, 0700, true);
        $this->withInactiveModules([]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{PersonalDataSubject}>
     */
    public static function subjects(): iterable
    {
        yield 'an account' => [PersonalDataSubject::forAccount('9f1c2b7e-1d2a-4c3b-8e4f-5a6b7c8d9e0f', 'ana@example.com')];
        yield 'an address with no account' => [PersonalDataSubject::forEmail('ana@example.com')];
    }

    #[DataProvider('subjects')]
    public function test_it_writes_a_page_and_one_json_per_source(PersonalDataSubject $subject): void
    {
        $asked = [];
        $this->offerPersonalData(
            new FakePersonalDataSource('core.account', export: function (PersonalDataSubject $given) use (&$asked): PersonalDataExportDTO {
                $asked[] = $given->email();

                return new PersonalDataExportDTO(['name' => 'Ana Muñoz', 'url' => 'https://example.com/a'], [new PersonalDataRecordDTO('Tu cuenta', ['Nombre' => 'Ana Muñoz'])]);
            }, label: 'Cuenta'),
            new FakePersonalDataSource('forum.posts', label: 'Mensajes del foro'),
        );

        $result = $this->build($subject);

        $this->assertTrue($result->written);
        $this->assertSame(['ana@example.com'], $asked);
        $this->assertSame(filesize($this->destination()), $result->bytes);
        $this->assertSame(['index.html', 'datos/core.account.json', 'datos/forum.posts.json'], $this->names());

        $json = $this->entry('datos/core.account.json');
        $this->assertStringContainsString('Ana Muñoz', $json, 'Readable UTF-8, never \u escapes');
        $this->assertStringContainsString('https://example.com/a', $json);
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('core.account', $decoded['source']);
        $this->assertSame('Cuenta', $decoded['label']);
        $this->assertSame(['name' => 'Ana Muñoz', 'url' => 'https://example.com/a'], $decoded['data']);

        // Nothing kept is an object too, like any other source's data
        $this->assertStringContainsString('"data": {}', $this->entry('datos/forum.posts.json'));

        $page = $this->entry('index.html');
        $this->assertStringContainsString('Ana Muñoz', $page);
        $this->assertStringContainsString('Mensajes del foro', $page);
        $this->assertStringContainsString('No guardamos nada tuyo aquí.', $page);
    }

    public function test_the_page_says_why_each_thing_is_kept(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource('core.account'));

        $this->build();

        $page = $this->entry('index.html');
        $this->assertStringContainsString('Probar el contrato', $page);
        $this->assertStringContainsString('Consentimiento', $page);
    }

    public function test_everything_people_write_is_drawn_as_text(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource(
            'core.account',
            export: static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(
                ['note' => self::HOSTILE],
                [new PersonalDataRecordDTO(self::HOSTILE, [self::HOSTILE => self::HOSTILE])],
            ),
            label: self::HOSTILE,
        ));
        $this->withInactiveModules([self::HOSTILE]);
        $this->withUndeclaredModules('<img src=x onerror=alert(2)>');

        $this->build();

        $xpath = $this->xpath();
        $this->assertCount(0, $this->nodes($xpath, '//script|//img|//iframe|//object|//embed|//form'));
        $this->assertCount(0, $this->nodes($xpath, '//@*[starts-with(name(), "on")]'));
        $this->assertSame(self::HOSTILE, trim((string) $this->nodes($xpath, '//dd')[0]->textContent));
        $this->assertSame(self::HOSTILE, trim((string) $this->nodes($xpath, '//dt')[0]->textContent));
    }

    public function test_the_page_stands_alone_and_can_be_read_with_a_screen_reader(): void
    {
        $this->offerPersonalData(
            new FakePersonalDataSource('core.account', export: static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['a' => 1], [new PersonalDataRecordDTO('Tu cuenta', ['Nombre' => 'Ana'])])),
            new FakePersonalDataSource('forum.posts'),
        );

        $this->build();

        $page = $this->entry('index.html');
        $this->assertStringStartsWith('<!DOCTYPE html>', $page);
        $this->assertStringContainsString("default-src 'none'", $page);
        $this->assertDoesNotMatchRegularExpression('/url\(|@import/i', $page);

        $xpath = $this->xpath();
        $this->assertSame('es', $this->nodes($xpath, '/html/@lang')[0]->nodeValue);
        $this->assertCount(1, $this->nodes($xpath, '//h1'));
        $this->assertCount(1, $this->nodes($xpath, '//main'));
        $this->assertCount(0, $this->nodes($xpath, '//link|//script|//@src|//@srcset'));

        // Only links to its own sections and to the files next to it
        $names = $this->names();
        foreach ($this->nodes($xpath, '//@href') as $href) {
            $target = (string) $href->nodeValue;
            if (str_starts_with($target, '#')) {
                $this->assertCount(1, $this->nodes($xpath, '//*[@id="'.substr($target, 1).'"]'), $target);
            } else {
                $this->assertContains($target, $names);
            }
        }
    }

    public function test_it_names_the_modules_left_out(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource('core.account'));
        $this->withInactiveModules(['game-tables', 'surveys']);

        $result = $this->build();

        $this->assertSame(['game-tables', 'surveys'], $result->inactiveModules);
        $page = $this->entry('index.html');
        $this->assertStringContainsString('game-tables', $page);
        $this->assertStringContainsString('surveys', $page);
    }

    /** Each module writes its texts as a sentence or not, and here they go in one line */
    public function test_a_text_that_ends_in_a_full_stop_does_not_get_another(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource('core.account', describe: static fn (): array => [
            new PersonalDataCategoryDTO('Tus retos.', 'Contar el total. Y dar la recompensa.', PersonalDataLegalBasis::Consent),
        ]));

        $this->build();

        $this->assertSame(
            'Tus retos. Para qué: Contar el total. Y dar la recompensa. Base legal: Consentimiento.',
            trim((string) $this->nodes($this->xpath(), '//section//li')[0]->textContent),
        );
    }

    /** Its data stays although nothing of it is left: the words must be true of it too (core#1070) */
    public function test_it_names_a_module_uninstalled_with_its_data_by_the_name_people_read(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource('core.account'));
        $this->withInactiveModules(['surveys'], uninstalled: ['Mesas de juego']);

        $result = $this->build();

        $this->assertSame(['surveys', 'Mesas de juego'], $result->inactiveModules);
        $note = (string) $this->nodes($this->xpath(), '//div[@class="note"]')[0]->textContent;
        $this->assertStringContainsString('Mesas de juego', $note);
        $this->assertStringContainsString('no estaban activas', $note);
        $this->assertStringNotContainsString('desactivad', $note);
    }

    /** Not the same as left out: nobody knows whether they keep anything of the person */
    public function test_it_names_apart_the_running_modules_that_did_not_say_what_they_keep(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource('core.account'));
        $this->withInactiveModules(['surveys']);
        $this->withUndeclaredModules('tournaments', 'surveys');

        $result = $this->build();

        $this->assertSame(['surveys'], $result->inactiveModules);
        $this->assertSame(['tournaments'], $result->undeclaredModules);
        $notes = $this->nodes($this->xpath(), '//div[@class="note"]');
        $this->assertCount(2, $notes);
        $this->assertStringContainsString('surveys', (string) $notes[0]->textContent);
        $this->assertStringNotContainsString('tournaments', (string) $notes[0]->textContent);
        $this->assertStringContainsString('Lo que puede faltar en esta copia', (string) $notes[1]->textContent);
        $this->assertStringContainsString('tournaments', (string) $notes[1]->textContent);
    }

    public function test_nothing_is_said_of_modules_when_none_is_left_out(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource('core.account'));

        $this->build();

        $this->assertStringNotContainsString('Lo que falta', $this->entry('index.html'));
        $this->assertStringNotContainsString('Lo que puede faltar', $this->entry('index.html'));
    }

    public function test_any_failing_source_leaves_no_file_at_all_and_is_named(): void
    {
        $fails = static fn (): PersonalDataExportDTO => throw new RuntimeException('ana@example.com');
        $this->offerPersonalData(
            new FakePersonalDataSource('core.account'),
            new FakePersonalDataSource('forum.posts', export: $fails),
            new FakePersonalDataSource('surveys.answers', export: $fails),
        );

        $result = $this->build();

        $this->assertFalse($result->written);
        $this->assertSame(['forum.posts', 'surveys.answers'], $result->failedSources);
        $this->assertSame([], $this->leftBehind());
    }

    public function test_a_source_that_cannot_be_described_fails_it_too(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource('core.account', describe: static fn (): array => []));

        $result = $this->build();

        $this->assertFalse($result->written);
        $this->assertSame(['core.account'], $result->failedSources);
        $this->assertSame([], $this->leftBehind());
    }

    public function test_only_its_owner_can_read_the_file_and_nothing_else_is_left(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource('core.account'));

        $this->build();

        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->destination())), -4));
        $this->assertSame(['copy.zip'], $this->leftBehind());
    }

    public function test_a_folder_that_is_not_there_says_nothing_of_the_person(): void
    {
        $this->offerPersonalData(new FakePersonalDataSource('core.account'));

        try {
            $this->app->make(PersonalDataArchiveBuilderInterface::class)->build(PersonalDataSubject::forEmail('ana@example.com'), $this->folder.'/missing/copy.zip');
            $this->fail('Expected an exception');
        } catch (PersonalDataArchiveException $exception) {
            $this->assertStringNotContainsString('ana@example.com', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    public function test_many_records_all_reach_the_page(): void
    {
        $records = array_map(static fn (int $i): PersonalDataRecordDTO => new PersonalDataRecordDTO('Mensaje '.$i, ['Texto' => 'texto-'.$i.'.']), range(1, 450));
        $this->offerPersonalData(new FakePersonalDataSource('core.account', export: static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['n' => 450], $records)));

        $this->build();

        $this->assertSame(450, substr_count($this->entry('index.html'), '<dd'));
        $this->assertStringContainsString('texto-450.', $this->entry('index.html'));
    }

    /** core#1093: the person gets the same copy, however the source hands it over */
    public function test_a_source_in_batches_gives_the_same_files_as_all_at_once(): void
    {
        $this->travelTo('2026-12-27 10:00:00');
        $batches = [
            new PersonalDataExportDTO(['messages' => [['body' => "Hola\ny adiós"], ['body' => 'Dos']]], [new PersonalDataRecordDTO('Mensaje', ['Texto' => 'Hola']), new PersonalDataRecordDTO('Mensaje', ['Texto' => 'Dos'])]),
            PersonalDataExportDTO::nothing(),
            new PersonalDataExportDTO(['messages' => [['body' => 'Tres']], 'who' => 'anyone', 'blocks' => []], [new PersonalDataRecordDTO('Mensaje', ['Texto' => 'Tres'])]),
        ];
        $source = new FakeBatchPersonalDataSource('core.account', static fn (): array => $batches);

        $this->offerPersonalData(new FakePersonalDataSource('core.account', export: $source->exportFor(...)));
        $this->assertTrue($this->build()->written);
        $whole = [$this->entry('datos/core.account.json'), $this->entry('index.html')];
        File::delete($this->destination());

        $this->offerPersonalData($source);
        $this->assertTrue($this->build()->written);

        $this->assertSame($whole, [$this->entry('datos/core.account.json'), $this->entry('index.html')]);
        $this->assertCount(3, json_decode($whole[0], true, flags: JSON_THROW_ON_ERROR)['data']['messages']);
    }

    public function test_a_source_in_batches_with_nothing_says_so(): void
    {
        $this->offerPersonalData(new FakeBatchPersonalDataSource('core.account', static fn (): array => []));

        $this->build();

        $this->assertStringContainsString('"data": {}', $this->entry('datos/core.account.json'));
        $this->assertSame(1, substr_count($this->entry('index.html'), 'No guardamos nada tuyo aquí.'));
    }

    /**
     * @return iterable<string, array{Closure(): iterable<mixed>}>
     */
    public static function batchesThatFailHalfWay(): iterable
    {
        $batch = static fn (string $key): PersonalDataExportDTO => new PersonalDataExportDTO([$key => [1]], [new PersonalDataRecordDTO('Mensaje', [])]);

        yield 'the source throws' => [static function () use ($batch): Generator {
            yield $batch('messages');
            throw new RuntimeException('ana@example.com');
        }];
        yield 'a key comes back once closed' => [static fn (): array => [$batch('messages'), $batch('blocks'), $batch('messages')]];
        yield 'something else than a batch' => [static fn (): array => [$batch('messages'), ['messages' => [2]]]];
    }

    /**
     * @param  Closure(): iterable<mixed>  $batches
     */
    #[DataProvider('batchesThatFailHalfWay')]
    public function test_a_source_that_fails_half_way_leaves_no_file_at_all_and_is_named(Closure $batches): void
    {
        $this->offerPersonalData(
            new FakePersonalDataSource('core.account'),
            new FakeBatchPersonalDataSource('forum.posts', $batches),
            new FakePersonalDataSource('surveys.answers', export: static fn (): PersonalDataExportDTO => throw new RuntimeException('x')),
        );

        $result = $this->build();

        $this->assertFalse($result->written);
        $this->assertSame(['forum.posts', 'surveys.answers'], $result->failedSources, 'The rest is still read, to name all of them at once.');
        $this->assertSame([], $this->leftBehind());
    }

    /**
     * core#1093: what a copy takes depends on the batch, not on the account. Ten times the data, 60 MB of
     * it, in the memory of one batch: whole, it would take several times its size.
     */
    public function test_the_memory_does_not_grow_with_the_data(): void
    {
        $takes = function (int $batches): int {
            $this->offerPersonalData(new FakeBatchPersonalDataSource('core.account', static function () use ($batches): Generator {
                for ($batch = 0; $batch < $batches; $batch++) {
                    $texts = array_map(static fn (int $row): string => str_repeat(md5($batch.'-'.$row), 96), range(1, 50));
                    yield new PersonalDataExportDTO(['messages' => $texts], array_map(static fn (string $text): PersonalDataRecordDTO => new PersonalDataRecordDTO('Mensaje', ['Texto' => $text]), $texts));
                }
            }));
            File::delete($this->destination());
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $this->assertTrue($this->build()->written);

            return memory_get_peak_usage() - $before;
        };

        $takes(1);
        $small = $takes(40);
        $large = $takes(400);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->destination(), ZipArchive::RDONLY));
        $this->assertGreaterThan(60_000_000, $zip->statName('datos/core.account.json')['size'] ?? 0, 'The large one is really large.');
        $zip->close();
        $this->assertLessThan(8 * 1024 * 1024, $large, 'It takes a few batches of 150 KB, never the 60 MB.');
        $this->assertLessThan(2 * 1024 * 1024, $large - $small, 'Ten times the data takes the same.');
    }

    // The files the person sent (core#1155)

    public function test_the_files_go_in_a_folder_of_their_source_linked_from_their_record(): void
    {
        $this->offerPersonalData(
            $this->sourceWithFiles('surveys.answers', $this->file('../Mi foto #1.jpg', 'one'), $this->file('mi foto #1.jpg', 'two')),
            $this->sourceWithFiles('forum.posts', new PersonalDataAttachmentDTO('mi foto #1.jpg', 'image/jpeg', 5, static fn (): StreamInterface => Utils::streamFor('three'))),
        );

        $result = $this->build();

        $this->assertTrue($result->written);
        $this->assertSame([11, 0], [$result->attachmentBytes, $result->attachmentsLeftOut]);
        $this->assertSame('one', $this->entry('archivos/surveys.answers/Mi foto #1.jpg'));
        $this->assertSame('two', $this->entry('archivos/surveys.answers/mi foto #1 (2).jpg'));
        $this->assertSame('three', $this->entry('archivos/forum.posts/mi foto #1.jpg'));

        $links = array_map(static fn (DOMNode $node): string => rawurldecode((string) $node->nodeValue), $this->nodes($this->xpath(), '//main//li/a/@href'));
        $this->assertSame(['archivos/forum.posts/mi foto #1.jpg', 'archivos/surveys.answers/Mi foto #1.jpg', 'archivos/surveys.answers/mi foto #1 (2).jpg'], $links);
        $page = $this->entry('index.html');
        $this->assertStringContainsString('En la carpeta &quot;archivos&quot;', $page);
        $this->assertStringNotContainsString('Archivos que no caben', $page);

        $json = json_decode($this->entry('datos/surveys.answers.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['name' => '../Mi foto #1.jpg', 'type' => 'image/jpeg', 'bytes' => 3, 'status' => 'included', 'file' => 'archivos/surveys.answers/Mi foto #1.jpg'], $json['attachments'][0]);
        $this->assertSame([], glob($this->folder.'/.work-*'));
    }

    public function test_what_a_browser_would_run_is_in_the_folder_without_a_link(): void
    {
        $page = '<script>alert(1)</script>';
        $open = static fn (): StreamInterface => Utils::streamFor($page);
        $this->offerPersonalData($this->sourceWithFiles('surveys.answers',
            new PersonalDataAttachmentDTO('informe.html', 'application/pdf', strlen($page), $open),
            new PersonalDataAttachmentDTO('web.html', 'text/html', strlen($page), $open),
            new PersonalDataAttachmentDTO('dibujo.svg', 'image/svg+xml', strlen($page), $open),
        ));

        $this->assertTrue($this->build()->written);

        $links = array_map(static fn (DOMNode $node): string => (string) $node->nodeValue, $this->nodes($this->xpath(), '//main//li/a/@href'));
        $this->assertSame(['archivos/surveys.answers/informe.html.pdf'], $links);
        $this->assertSame($page, $this->entry('archivos/surveys.answers/web.html'));
        $this->assertSame($page, $this->entry('archivos/surveys.answers/dibujo.svg'));
        $this->assertStringContainsString('<bdi>web.html</bdi> (25 B). Está en la carpeta &quot;archivos&quot;, sin enlace por seguridad.', $this->entry('index.html'));
    }

    /** Whatever unpacks it reads the name as it was written only when the ZIP says it is UTF-8 */
    public function test_a_name_with_accents_is_marked_as_utf_8_in_the_zip(): void
    {
        $this->offerPersonalData($this->sourceWithFiles('surveys.answers', $this->file("Ficha de Iñigo, an\u{0303}o 2, «épica».jpg", 'x')));

        $this->assertTrue($this->build()->written);

        $name = 'archivos/surveys.answers/Ficha de Iñigo, año 2, «épica».jpg';
        $this->assertSame('x', $this->entry($name));
        $zip = (string) file_get_contents($this->destination());
        $inDirectory = strrpos($zip, $name);
        $this->assertIsInt($inDirectory);
        // The entry of the central directory: 46 bytes before the name, its flags after the first eight
        $entry = substr($zip, $inDirectory - 46, 46);
        $this->assertSame("PK\x01\x02", substr($entry, 0, 4));
        $flags = unpack('v', substr($entry, 8, 2));
        $this->assertIsArray($flags);
        $this->assertSame(0x0800, $flags[1] & 0x0800);
        $this->assertStringContainsString('href="archivos/surveys.answers/'.rawurlencode('Ficha de Iñigo, año 2, «épica».jpg').'"', $this->entry('index.html'));
    }

    public function test_a_file_that_does_not_fit_is_named_without_opening_it_and_a_smaller_one_still_goes(): void
    {
        $this->offerPersonalData($this->sourceWithFiles('surveys.answers',
            $this->file('primera.jpg', 'abc'),
            new PersonalDataAttachmentDTO(self::HOSTILE.'.jpg', 'image/jpeg', 3 * 1024 * 1024 + 209716, static fn (): never => throw new RuntimeException('opened')),
            $this->file('ultima.jpg', 'de'),
        ));

        $result = $this->build(maxAttachmentBytes: 5);

        $this->assertTrue($result->written);
        $this->assertSame([5, 1], [$result->attachmentBytes, $result->attachmentsLeftOut]);
        $this->assertSame(['index.html', 'datos/surveys.answers.json', 'archivos/surveys.answers/primera.jpg', 'archivos/surveys.answers/ultima.jpg'], $this->names());
        $text = (string) preg_replace('/\s+/', ' ', $this->xpath()->document->textContent);
        $this->assertStringContainsString('Archivos que no caben Un archivo tuyo no cabe en esta copia.', $text);
        $this->assertStringContainsString('.jpg (3,2 MB). No cabe en esta copia. Si lo quieres, pídeselo a la asociación.', $text);
        $this->assertStringNotContainsString('<script', $this->entry('index.html'));
        $json = json_decode($this->entry('datos/surveys.answers.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([['included', 'left_out', 'included'], null], [array_column($json['attachments'], 'status'), $json['attachments'][1]['file']]);
    }

    public function test_a_file_that_is_gone_is_said_on_the_page(): void
    {
        $this->offerPersonalData($this->sourceWithFiles('surveys.answers', new PersonalDataAttachmentDTO('foto.jpg', 'image/jpeg', 2048, static fn (): null => null)));

        $result = $this->build();

        $this->assertTrue($result->written);
        $this->assertSame([0, 0], [$result->attachmentBytes, $result->attachmentsLeftOut]);
        $this->assertStringContainsString('<bdi>foto.jpg</bdi> (2 KB). Este archivo ya no está en la web.', $this->entry('index.html'));
        $this->assertStringNotContainsString('En la carpeta', $this->entry('index.html'));
    }

    /**
     * @return iterable<string, array{int, Closure(): mixed}>
     */
    public static function filesThatCannotBeRead(): iterable
    {
        yield 'it does not open' => [3, static fn (): never => throw new RuntimeException('dni-ana.jpg')];
        yield 'it is cut' => [4, static fn (): StreamInterface => Utils::streamFor('abc')];
        yield 'it goes on' => [2, static fn (): StreamInterface => Utils::streamFor('abc')];
        yield 'it fails half way' => [3, static fn (): StreamInterface => new PumpStream(static fn (): never => throw new RuntimeException('dni-ana.jpg'))];
        yield 'fopen() cannot' => [3, static fn (): bool => false];
        yield 'something else than a file' => [3, static fn (): string => 'abc'];
    }

    /**
     * @param  Closure(): mixed  $open
     */
    #[DataProvider('filesThatCannotBeRead')]
    public function test_a_file_that_cannot_be_read_fails_its_source_and_the_copy_without_naming_it(int $bytes, Closure $open): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, static function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.json_encode($message->context);
        });
        $this->offerPersonalData(
            $this->sourceWithFiles('surveys.answers', $this->file('antes.jpg', 'x'), new PersonalDataAttachmentDTO('dni-ana.jpg', 'image/jpeg', $bytes, $open)),
            new FakePersonalDataSource('tournaments.players', export: static fn (): PersonalDataExportDTO => throw new RuntimeException('x')),
        );

        $result = $this->build();

        $this->assertFalse($result->written);
        $this->assertSame(['surveys.answers', 'tournaments.players'], $result->failedSources);
        $this->assertSame([], $this->leftBehind());
        $this->assertStringContainsString('surveys.answers', implode("\n", $logged));
        $this->assertStringNotContainsString('ana', implode("\n", $logged));
    }

    public function test_it_never_takes_the_last_of_the_disk(): void
    {
        $this->offerPersonalData($this->sourceWithFiles('surveys.answers', new PersonalDataAttachmentDTO('foto.jpg', 'image/jpeg', 10 ** 17, static fn (): never => throw new RuntimeException('opened'))));

        try {
            $this->build(maxAttachmentBytes: PHP_INT_MAX);
            $this->fail('There is no such disk.');
        } catch (PersonalDataArchiveException $exception) {
            $this->assertStringContainsString('space', $exception->getMessage());
            $this->assertSame([], $exception->failedSources, 'No source is to blame.');
        }

        $this->assertSame([], $this->leftBehind());
    }

    public function test_the_memory_does_not_grow_with_the_files(): void
    {
        $large = $this->folder.'-large';
        $handle = fopen($large, 'wb');
        $this->assertIsResource($handle);
        ftruncate($handle, 60 * 1024 * 1024);
        fclose($handle);
        $this->offerPersonalData($this->sourceWithFiles('surveys.answers', new PersonalDataAttachmentDTO('video.mp4', 'video/mp4', 60 * 1024 * 1024, static fn (): mixed => fopen($large, 'rb'))));
        memory_reset_peak_usage();
        $before = memory_get_usage();

        try {
            $this->assertTrue($this->build()->written);
        } finally {
            unlink($large);
        }

        $this->assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    private function sourceWithFiles(string $key, PersonalDataAttachmentDTO ...$files): FakePersonalDataSource
    {
        return new FakePersonalDataSource($key, export: static fn (): PersonalDataExportDTO => new PersonalDataExportDTO(['answers' => [1]], [new PersonalDataRecordDTO('Respuesta', ['Pregunta' => 'Tu foto'], array_values($files))]));
    }

    private function file(string $name, string $content): PersonalDataAttachmentDTO
    {
        return new PersonalDataAttachmentDTO($name, 'image/jpeg', strlen($content), static function () use ($content): mixed {
            $stream = tmpfile();
            assert(is_resource($stream));
            fwrite($stream, $content);
            rewind($stream);

            return $stream;
        });
    }

    private function build(?PersonalDataSubject $subject = null, int $maxAttachmentBytes = DataExportRules::MAX_ATTACHMENT_BYTES): PersonalDataArchiveDTO
    {
        return $this->app->make(PersonalDataArchiveBuilderInterface::class)
            ->build($subject ?? PersonalDataSubject::forEmail('ana@example.com'), $this->destination(), $maxAttachmentBytes);
    }

    private function destination(): string
    {
        return $this->folder.'/copy.zip';
    }

    /**
     * @return list<string>
     */
    private function leftBehind(): array
    {
        return array_values(array_diff(scandir($this->folder) ?: [], ['.', '..']));
    }

    /**
     * @return list<string>
     */
    private function names(): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->destination(), ZipArchive::RDONLY));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();

        return $names;
    }

    private function entry(string $name): string
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->destination(), ZipArchive::RDONLY));
        $content = $zip->getFromName($name);
        $zip->close();
        $this->assertIsString($content, $name);

        return $content;
    }

    private function xpath(): DOMXPath
    {
        $document = new DOMDocument;
        $this->assertTrue($document->loadHTML($this->entry('index.html'), LIBXML_NOERROR | LIBXML_NOWARNING));

        return new DOMXPath($document);
    }

    /**
     * @return list<DOMNode>
     */
    private function nodes(DOMXPath $xpath, string $query): array
    {
        $found = $xpath->query($query);
        $this->assertNotFalse($found);

        return array_values(array_filter(iterator_to_array($found), static fn (object $node): bool => $node instanceof DOMNode));
    }
}
