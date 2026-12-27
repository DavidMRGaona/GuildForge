<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Exports;

use App\Application\PersonalData\DTOs\PersonalDataArchiveDTO;
use App\Application\PersonalData\DTOs\PersonalDataAttachmentDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceDescriptionDTO;
use App\Application\PersonalData\Enums\PersonalDataReadOutcome;
use App\Application\PersonalData\Services\PersonalDataArchiveBuilderInterface;
use App\Application\PersonalData\Services\PersonalDataBatchReaderInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PersonalData\Exceptions\PersonalDataArchiveException;
use App\Domain\PersonalData\Exports\DataExportRules;
use App\Domain\PersonalData\ValueObjects\PersonalDataSourceKey;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

/**
 * Writes the ZIP source by source (core#1058), and each source batch by batch (core#1093): each one is
 * read, written to disk and let go before the next, so the memory it takes is that of the largest batch
 * and not of the whole account. The person's files (core#1155) are copied one by one. Everything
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
        private PersonalDataReaderInterface $sources,
        private PersonalDataBatchReaderInterface $reader,
        private PersonalDataArchivePage $page,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function build(PersonalDataSubject $subject, string $destination, int $maxAttachmentBytes = DataExportRules::MAX_ATTACHMENT_BYTES): PersonalDataArchiveDTO
    {
        $work = dirname($destination).'/'.self::WORK_PREFIX.Str::random(24);

        try {
            return $this->write($subject, $work, $destination, new ArchiveAttachments($work, $maxAttachmentBytes));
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

    private function write(PersonalDataSubject $subject, string $work, string $destination, ArchiveAttachments $attachments): PersonalDataArchiveDTO
    {
        $descriptions = $this->sources->describe();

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
        $page = ArchiveFile::create($work.'/sections.html');

        $failed = [];
        $toReview = [];
        foreach ($sources as $index => ['source' => $source, 'file' => $file]) {
            // Once one failed the rest is still read, so the administration learns every source to fix at once
            $needsReview = $failed === []
                ? $this->writeSource($subject, $source, $work.'/'.$index.'.json', $page, $file, $attachments)
                : $this->read($subject, $source, static fn (): null => null);

            if ($needsReview === null) {
                $failed[] = $source->key;
            } elseif ($needsReview) {
                $toReview[] = $source->key;
            }
        }

        $page->append($this->page->closing());
        $page->close();

        if ($failed !== []) {
            return PersonalDataArchiveDTO::failed($failed);
        }

        // Written last, since it says how many files did not fit
        $index = ArchiveFile::create($work.'/index.html');
        $index->append($this->page->opening($descriptions->sources, $descriptions->inactiveModules, $descriptions->undeclaredModules, count($attachments->files()), $attachments->leftOut()));
        $index->appendFile($work.'/sections.html');
        $index->close();

        $this->pack($work, array_column($sources, 'file'), $attachments->files());

        if (! @rename($work.'/copy.zip', $destination)) {
            throw PersonalDataArchiveException::notWritten('move');
        }

        return PersonalDataArchiveDTO::written((int) filesize($destination), $descriptions->inactiveModules, $descriptions->undeclaredModules, $toReview, $attachments->bytes(), $attachments->leftOut());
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

    /**
     * Both versions of a source, as its batches come.
     *
     * @return bool|null whether it needs a review; null when it failed, and what was written of it is worth nothing
     */
    private function writeSource(PersonalDataSubject $subject, PersonalDataSourceDescriptionDTO $source, string $path, ArchiveFile $page, string $file, ArchiveAttachments $attachments): ?bool
    {
        $json = SourceJsonFile::create($path, [
            'source' => $source->key,
            'label' => $source->label,
            'exported_at' => $this->timezone->iso(now()),
        ]);
        $isEmpty = true;
        $unreadable = false;

        $needsReview = $this->read($subject, $source, function (PersonalDataExportDTO $batch) use ($json, $page, $source, $file, $attachments, &$isEmpty, &$unreadable): void {
            // The rest is only read to know whether it fails too
            if ($unreadable) {
                return;
            }

            if ($isEmpty) {
                $page->append($this->page->sectionOpening($source, $file, false));
                $isEmpty = false;
            }

            $json->add($batch->data);

            foreach (array_chunk($batch->records, self::RECORDS_AT_ONCE) as $records) {
                try {
                    $records = $this->withFiles($records, $source->key, $attachments);
                } catch (UnreadableAttachmentException $exception) {
                    Log::warning('A file of somebody cannot be read for the copy of their data, so there is no copy.', ['key' => $source->key, 'reason' => $exception->getMessage()]);
                    $unreadable = true;

                    return;
                }

                foreach (array_merge([], ...array_column($records, 'files')) as $attachment) {
                    $json->attach($attachment);
                }

                $page->append($this->page->records($records));
            }
        });

        if ($isEmpty) {
            $page->append($this->page->sectionOpening($source, $file, true));
        }

        $page->append($this->page->sectionClosing());
        $json->close();

        return $unreadable ? null : $needsReview;
    }

    /**
     * Each record with what became of its files.
     *
     * @param  list<PersonalDataRecordDTO>  $records
     * @return list<array{record: PersonalDataRecordDTO, files: list<ArchivedAttachment>}>
     */
    private function withFiles(array $records, string $source, ArchiveAttachments $attachments): array
    {
        return array_map(static fn (PersonalDataRecordDTO $record): array => [
            'record' => $record,
            'files' => array_map(static fn (PersonalDataAttachmentDTO $attachment): ArchivedAttachment => $attachments->take($source, $attachment), $record->attachments),
        ], $records);
    }

    /**
     * @param  Closure(PersonalDataExportDTO): mixed  $take
     * @return bool|null whether it needs a review; null when it failed
     */
    private function read(PersonalDataSubject $subject, PersonalDataSourceDescriptionDTO $source, Closure $take): ?bool
    {
        $needsReview = false;
        $outcome = $this->reader->readInBatches($source->key, $subject, static function (PersonalDataExportDTO $batch) use ($take, &$needsReview): void {
            $needsReview = $batch->needsReview;
            $take($batch);
        });

        return $outcome === PersonalDataReadOutcome::Read ? $needsReview : null;
    }

    /**
     * @param  list<string>  $files  name inside the ZIP of each JSON file, in the order they were written
     * @param  array<string, string>  $attachments  path on the disk => name inside the ZIP
     */
    private function pack(string $work, array $files, array $attachments): void
    {
        $zip = new ZipArchive;
        $path = $work.'/copy.zip';

        $packed = $zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) === true
            && $zip->addFile($work.'/index.html', 'index.html');

        foreach ($files as $index => $name) {
            $packed = $packed && $zip->addFile($work.'/'.$index.'.json', $name);
        }

        foreach ($attachments as $attachment => $name) {
            // As they are: pictures and PDF files hardly shrink, and what they take is known beforehand
            $packed = $packed && $zip->addFile($attachment, $name, flags: ZipArchive::FL_ENC_UTF_8) && $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }

        // The files are read and compressed here, one by one
        if (! $packed || ! @$zip->close() || ! chmod($path, 0600)) {
            throw PersonalDataArchiveException::notWritten('zip');
        }
    }
}
