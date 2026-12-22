<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Application\PrivateFiles\Services\PrivateFileStoreInterface;
use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\Exceptions\PrivateFileUnavailableException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRules;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The download of a private file (core#1015): the site reads it from the store and hands it over itself,
 * so the browser never gets an address of the store. The type is the kind read when the file was stored;
 * a PDF or an image opens in the browser and spreadsheets are saved. The name comes from a title the module gives,
 * cleaned, never from the uploaded file's name. Nothing in between may keep or index it.
 *
 * Decide who may read the file before calling: this class checks nothing about the person.
 */
final readonly class PrivateFileResponder
{
    private const int CHUNK_BYTES = 65536;

    public function __construct(
        private PrivateFileStoreInterface $store,
    ) {}

    /**
     * The file is opened before the answer starts, so a store failure throws here and the caller still
     * chooses what to answer.
     *
     * @throws PrivateFileRefusedException|PrivateFileUnavailableException
     */
    public function respond(string $path, PrivateFileKind $kind, string $title): StreamedResponse
    {
        $body = $this->store->open($path);
        $name = $this->name($title, $kind);
        $headers = [
            'Content-Type' => $kind->mimeType(),
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $kind->opensInBrowser() ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                $name,
                $this->asciiName($name),
            ),
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($body->getSize() !== null) {
            $headers['Content-Length'] = (string) $body->getSize();
        }

        return new StreamedResponse(static function () use ($body): void {
            while (! $body->eof()) {
                echo $body->read(self::CHUNK_BYTES);
                flush();
            }

            $body->close();
        }, 200, $headers);
    }

    /**
     * The title without control, format or bidi characters, path separators or characters systems refuse
     * in names, cut, with the kind's extension.
     */
    private function name(string $title, PrivateFileKind $kind): string
    {
        $name = (string) preg_replace('/[\p{C}]+/u', ' ', mb_scrub($title, 'UTF-8'));
        $name = (string) preg_replace('#["/\\\\:*?<>|]+#u', '-', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name), " .-\t");
        $name = rtrim(mb_substr($name, 0, PrivateFileRules::DOWNLOAD_NAME_LENGTH), ' .');

        return ($name !== '' ? $name : (string) __('private_files.download_name')).'.'.$kind->extension();
    }

    private function asciiName(string $name): string
    {
        $ascii = (string) preg_replace('/[^A-Za-z0-9._ -]+/', '-', Str::ascii($name));

        return $ascii !== '' ? $ascii : 'document';
    }
}
