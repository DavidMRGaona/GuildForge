<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Application\PersonalData\DTOs\PersonalDataArchiveDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceDescriptionDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceExportDTO;
use App\Application\PersonalData\Services\PersonalDataArchiveBuilderInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PersonalData\Exceptions\PersonalDataArchiveException;
use App\Domain\PersonalData\ValueObjects\PersonalDataSourceKey;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

/**
 * Writes the ZIP source by source (core#1058): each one is read, written to disk and let go before the
 * next, so the memory it takes is that of the largest source and not of the whole account. Everything
 * is prepared in a folder of its own next to the destination, only its owner may enter it, and the ZIP
 * is moved into place once closed: whoever looks sees it whole or not at all. The folder always goes,
 * whatever happens.
 */
final readonly class PersonalDataArchiveBuilder implements PersonalDataArchiveBuilderInterface
{
    /** Folders where a ZIP is being prepared start like this, so the cleaning finds those a dead process left */
    public const string WORK_PREFIX = '.work-';

    /** Folder of the JSON files inside the ZIP */
    private const string DATA_FOLDER = 'datos/';

    private const int RECORDS_AT_ONCE = 200;

    public function __construct(
        private PersonalDataReaderInterface $reader,
        private PersonalDataArchivePage $page,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function build(PersonalDataSubject $subject, string $destination): PersonalDataArchiveDTO
    {
        $work = dirname($destination).'/'.self::WORK_PREFIX.Str::random(24);

        try {
            return $this->write($subject, $work, $destination);
        } catch (PersonalDataArchiveException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Never as the previous one: its message, or the arguments in its trace, may hold the data
            throw PersonalDataArchiveException::unexpected($exception);
        } finally {
            if (is_dir($work)) {
                File::deleteDirectory($work);
            }
        }
    }

    private function write(PersonalDataSubject $subject, string $work, string $destination): PersonalDataArchiveDTO
    {
        $descriptions = $this->reader->describe();

        if (! $descriptions->isRead()) {
            return PersonalDataArchiveDTO::failed($descriptions->failedSources);
        }

        if (! @mkdir($work, 0700)) {
            throw PersonalDataArchiveException::notWritten('folder');
        }

        $sources = array_map(fn (PersonalDataSourceDescriptionDTO $source): array => [
            'source' => $source,
            'file' => self::DATA_FOLDER.$this->fileName($source->key),
        ], $descriptions->sources);
        $page = $this->create($work.'/index.html');
        $this->append($page, $this->page->opening($descriptions->sources, $descriptions->inactiveModules, $descriptions->undeclaredModules));

        $failed = [];
        $toReview = [];
        foreach ($sources as $index => ['source' => $source, 'file' => $file]) {
            $result = $this->reader->exportFrom($source->key, $subject);

            if (! $result->export instanceof PersonalDataSourceExportDTO) {
                // The rest is still read, so the administration learns every source to fix at once
                $failed[] = $source->key;
            } elseif ($failed === []) {
                if ($result->export->export->needsReview) {
                    $toReview[] = $source->key;
                }
                $this->writeJson($work.'/'.$index.'.json', $result->export);
                $this->writeSection($page, $source, $file, $result->export);
            }

            unset($result);
        }

        $this->append($page, $this->page->closing());
        fclose($page);

        if ($failed !== []) {
            return PersonalDataArchiveDTO::failed($failed);
        }

        $this->pack($work, array_column($sources, 'file'));

        if (! @rename($work.'/copy.zip', $destination)) {
            throw PersonalDataArchiveException::notWritten('move');
        }

        return PersonalDataArchiveDTO::written((int) filesize($destination), $descriptions->inactiveModules, $descriptions->undeclaredModules, $toReview);
    }

    /**
     * The key's own rules leave only lower case letters, digits, hyphens, underscores and one dot, so
     * no key can name a file anywhere else; checked again here, where it becomes a path.
     */
    private function fileName(string $key): string
    {
        $key = PersonalDataSourceKey::tryFrom($key);

        if (! $key instanceof PersonalDataSourceKey) {
            throw PersonalDataArchiveException::notWritten('name');
        }

        return $key->value.'.json';
    }

    private function writeJson(string $path, PersonalDataSourceExportDTO $source): void
    {
        $file = $this->create($path);
        $this->append($file, json_encode([
            'source' => $source->key,
            'label' => $source->label,
            'exported_at' => $this->timezone->iso(now()),
            'data' => (object) $source->export->data,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n");
        fclose($file);
    }

    /**
     * @param  resource  $page
     */
    private function writeSection($page, PersonalDataSourceDescriptionDTO $source, string $file, PersonalDataSourceExportDTO $export): void
    {
        $this->append($page, $this->page->sectionOpening($source, $file, $export->export->isEmpty()));

        foreach (array_chunk($export->export->records, self::RECORDS_AT_ONCE) as $records) {
            $this->append($page, $this->page->records($records));
        }

        $this->append($page, $this->page->sectionClosing());
    }

    /**
     * @param  list<string>  $files  name inside the ZIP of each JSON file, in the order they were written
     */
    private function pack(string $work, array $files): void
    {
        $zip = new ZipArchive;
        $path = $work.'/copy.zip';

        $packed = $zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) === true
            && $zip->addFile($work.'/index.html', 'index.html');

        foreach ($files as $index => $name) {
            $packed = $packed && $zip->addFile($work.'/'.$index.'.json', $name);
        }

        // The files are read and compressed here, one by one
        if (! $packed || ! @$zip->close() || ! chmod($path, 0600)) {
            throw PersonalDataArchiveException::notWritten('zip');
        }
    }

    /**
     * @return resource
     */
    private function create(string $path)
    {
        $file = @fopen($path, 'xb');

        if ($file === false) {
            throw PersonalDataArchiveException::notWritten('file');
        }

        return $file;
    }

    /**
     * @param  resource  $file
     */
    private function append($file, #[\SensitiveParameter] string $text): void
    {
        // A full disk writes less than asked: a cut page must never look whole
        if (@fwrite($file, $text) !== strlen($text)) {
            throw PersonalDataArchiveException::notWritten('content');
        }
    }
}
