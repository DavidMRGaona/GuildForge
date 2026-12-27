# Private files

Some files may only be read by some people: minutes, annual accounts, receipts. The core keeps them for modules in Cloudinary as **private** resources behind one contract, and hands them over itself: the browser never gets an address of the store, so a copied link is useless outside the site. Modules never call the Cloudinary SDK. For the rest of the module SDK, see the [module development guide](./README.md).

Requirement: set `requires.core` in `module.json` to the core release that introduces the contract (the one with core#1015). An older core has no binding for it. Images need the release with core#1025: an older one has no such kinds.

## How it works

- A file is stored as a `raw` resource with the `private` delivery type, under `<prefix>/<folder><uuid>`. The id is random and the original name is not kept. Images are `raw` too: Cloudinary opens the transformed versions of a private `image` to anybody by default, and a raw file has none. An address without Cloudinary's signature answers 401.
- The site reads a file on the server through Cloudinary's download API, with an address signed for five minutes (`PrivateFileRules::READ_URL_SECONDS`), and streams it to the browser. Cloudinary's block on delivering PDF and ZIP files («Allow delivery of PDF and ZIP files», off on free accounts) does not affect that address, so no setting needs changing.
- The kind is read from the file's bytes, never from its name or the type the browser claims: PDF, `.xlsx` (never a macro-enabled workbook nor one carrying a macro project), `.ods` (without Basic or script folders), CSV (text in UTF-8 or Windows-1252) and JPEG, PNG and WebP images ([Images](#images)). Each module says which kinds it takes: one that lists only documents never gets an image.
- The file you hand over may have any name or extension: neither reaches Cloudinary nor any log, since the store checks and sends a temporary copy of its own, named at random without extension. It deletes it when it is done, also when a fatal error ends the request; copies left in the temporary folder, by a process that was killed or could not clean up, go with `private-files:prune-copies`, hourly, after an hour. The scheduler runs it, so it sees them where it shares the temporary folder with the uploading processes, as in the single production container. A file that cannot be copied whole is not stored (`PrivateFileUnavailableException`).
- A module sets its own maximum per call, at most 10 MB (`PrivateFileRules::MAX_BYTES`, the upload limit of Cloudinary's free plan). The size is checked before anything is sent.
- Every file goes under a folder a visible media source of the module claims, like any other upload ([Media sources](./media-sources.md)). The media library lists and keeps private files, names them «Documento privado» and never shows a preview, «Abrir original» or «Copiar URL» for them, whatever the source declares. They are deleted like any other file: only when no source uses them.
- **Never forward or keep an address Cloudinary gives for a private file.** The answer to an upload carries one (`secure_url`) signed for ever: whoever holds it reads the file without the site. The store never hands it out, the media catalog drops it, and a module never stores, logs, shows or sends any Cloudinary address of a private file, nor builds one. Keep only the path and the kind from `StoredPrivateFileDTO`.
- Storing and releasing are refused while impersonating, in both modes (Cloudinary is outside the rolled back transaction). Reading is allowed: it changes nothing.

## Storing a file

Resolve `App\Application\PrivateFiles\Services\PrivateFileStoreInterface` and call `store()` with a local path, the folder, the kinds you take and your maximum:

```php
use App\Application\PrivateFiles\Services\PrivateFileStoreInterface;
use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\Exceptions\PrivateFileUnavailableException;
use App\Domain\PrivateFiles\PrivateFileKind;
use Illuminate\Validation\ValidationException;

try {
    $stored = app(PrivateFileStoreInterface::class)->store(
        $upload->getRealPath(),
        'transparency/documents/',
        [PrivateFileKind::Pdf, PrivateFileKind::Xlsx, PrivateFileKind::Ods, PrivateFileKind::Csv],
        10 * 1024 * 1024,
    );
} catch (PrivateFileRefusedException $exception) {
    // $exception->reason is a PrivateFileRefusal; userMessage() is translated
    throw ValidationException::withMessages(['file' => $exception->userMessage()]);
}

$document->file_path = $stored->path;        // transparency/documents/<uuid>
$document->file_kind = $stored->kind->value; // pdf, xlsx, ods, csv, jpeg, png or webp
$document->file_bytes = $stored->bytes;
```

Keep the path and the kind with the record: the path opens or releases the file, the kind answers its download. `PrivateFileUnavailableException` means Cloudinary could not be reached or did not take the file: tell the person to try again later.

| Refusal (`PrivateFileRefusal`) | When |
|--------------------------------|------|
| `TooLarge` | The file is larger than your maximum (`maxBytes` on the exception) |
| `KindNotAccepted` | The bytes are none of your kinds (`accepted` on the exception) |
| `Unreadable` | The file is empty or cannot be read |
| `UnreadableImage` | An image that is damaged, or whose metadata cannot be removed for sure |
| `TooManyPixels` | A photo stored turned with more than 25 megapixels (`PrivateFileRules::MAX_TURNED_PIXELS`) |
| `TooLargeOnceUpright` | A photo within your maximum that goes over it once it is set upright (`maxBytes` on the exception) |
| `FolderNotClaimed` | The folder is malformed (lower-case segments, trailing slash), no media source claims it or the one that does is hidden; any doubt refuses it |
| `InvalidPath` | `open()` or `release()` got a path the store never gives |
| `EmptyPrefix` | The site has no storage prefix |
| `Impersonating` | A write or a release while impersonating |

An empty list of kinds, or a maximum below 1 byte or above 10 MB, is a programming error (`InvalidArgumentException`).

To show the error on the field before saving, add `App\Http\Rules\AcceptedPrivateFile` to the field's rules with the same kinds and maximum; the store checks again whatever the form says:

```php
use App\Http\Rules\AcceptedPrivateFile;

FileUpload::make('file')
    ->rules([new AcceptedPrivateFile([PrivateFileKind::Pdf, PrivateFileKind::Xlsx], 10 * 1024 * 1024)])
    ->maxSize(10 * 1024)
    ->storeFiles(false); // the local temporary file is handed to the store, never to a public disk
```

## Images

Photos of receipts and the like (core#1025): add `PrivateFileKind::Jpeg`, `PrivateFileKind::Png` and `PrivateFileKind::Webp` to the kinds you take. HEIC, HEIF, AVIF, TIFF, BMP, GIF and SVG are never taken.

- **Cleaned before they are stored.** Every image goes through the cleaning of any other upload ([Image metadata](./media-sources.md#image-metadata)): no EXIF (GPS position included), IPTC, XMP, comments nor embedded thumbnails; the colour profile stays. Unlike a public upload, an image is refused (`UnreadableImage`) when it is damaged (no picture, cut short) or when something but the picture and its colour profile would be left; it is never stored as it came. Optional parts the store does not know are taken away like metadata; only what cannot be taken away for sure makes it refuse the image. The compressed picture and the colour profile are not looked into: a photo damaged only inside may still be stored, and data hidden there on purpose is not searched for. The file you hand over is left untouched, metadata included: delete it once stored (with `storeFiles(false)` it stays in Livewire's temporary folder until its own daily cleaning).
- **Set upright.** A phone held upright stores the picture lying down with an EXIF orientation; the store turns it and encodes it again (quality 92). Any other photo keeps its picture byte for byte. An animated PNG or WebP keeps its frames and is never turned. Images are never resized, so small print stays readable.
- **Limits.** Turning a photo means decoding it whole, so one stored turned with more than 25 megapixels is refused (`TooManyPixels`); photos already upright have no such limit. Your maximum counts for the uploaded file and for the stored one: a photo that goes over it only once turned is refused with a message of its own (`TooLargeOnceUpright`). `StoredPrivateFileDTO::$bytes` is the size stored.
- **In the panel**, name the concrete types, never `image/*` nor `image/heic`: iOS then hands over a JPEG instead of its HEIC.

```php
$kinds = [PrivateFileKind::Pdf, PrivateFileKind::Jpeg, PrivateFileKind::Png, PrivateFileKind::Webp];

FileUpload::make('file')
    ->acceptedFileTypes(array_map(static fn (PrivateFileKind $kind): string => $kind->mimeType(), $kinds))
    ->rules([new AcceptedPrivateFile($kinds, 10 * 1024 * 1024)])
    ->maxSize(10 * 1024)
    ->storeFiles(false);
```

The rule checks the kind and the size of the upload; an image that is damaged, has too many pixels or grows too much is refused by `store()`, so always catch `PrivateFileRefusedException` and show its `userMessage()`.

## Serving a file

Decide first who may read the file, with the module's own rules, and answer the same 404 for a record that does not exist, a draft or a malformed id. Then hand the file over with `App\Http\Responses\PrivateFileResponder`:

```php
use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\Exceptions\PrivateFileUnavailableException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Http\Responses\PrivateFileResponder;
use Symfony\Component\HttpFoundation\StreamedResponse;

public function download(string $id, PrivateFileResponder $responder): StreamedResponse
{
    $document = $this->documents->findPublished($id) ?? abort(404);
    abort_unless($this->membership->isAssociationMember(auth()->user()), 404);

    try {
        return $responder->respond($document->file_path, PrivateFileKind::from($document->file_kind), $document->title);
    } catch (PrivateFileRefusedException|PrivateFileUnavailableException) {
        abort(503);
    }
}
```

The answer carries the kind's `Content-Type`, `inline` for a PDF or an image and `attachment` for spreadsheets, a file name built from the title (control, format and bidi characters and path separators dropped, cut to 120 characters, with an ASCII fallback), `Cache-Control: no-store, private`, `X-Robots-Tag: noindex, nofollow` and `X-Content-Type-Options: nosniff`. The file is opened before the answer starts, so a store failure throws in your controller. A refusal from Cloudinary is logged with the path, the status and Cloudinary's reason, never with the signed address.

Put the route in the `web` group with `auth` (so the email verification setting applies) and `KeepOutOfSearchEngines`, and consider a per-account limit with `ThrottleWhereListed`.

If you need the bytes without an answer, `open($path)` returns a PSR-7 stream. When the store answers that it does not have the file, the `PrivateFileUnavailableException` it throws has `$missing` true (core#1155): trying again will not help. Any other failure has it false and may pass.

> **Not proven against Cloudinary yet.** `$missing` only means that the download answered 404, and a wrong prefix or another account answers the same for every file. Before a source of personal data takes it as «gone», try it with the real store: a deleted file, a wrong prefix and a wrong account. Otherwise a badly configured site would tell people that their files are not there any more.

## Releasing a file

When a record no longer names its file (deleted, or given another one), call `release()` inside the transaction that changes the record:

```php
DB::transaction(function () use ($document, $store): void {
    $path = $document->file_path;
    $document->delete();
    $store->release($path);
});
```

Once the transaction commits, the core deletes the file if no media source uses it any more, as the media library would; any doubt keeps it, and it then shows as unused in the library. A replaced file goes the same way: store the new one first, save the record, then release the old path.

## The media source

Register a source for the folder, as for any other upload ([Media sources](./media-sources.md)). Report the stored path as it is (`transparency/documents/<uuid>`) and count soft-deleted records. Do not implement `ShowsMediaPreviews`: a private file never shows, but leaving it out keeps the module's other files hidden too. `EloquentColumnMediaSource` fits a column that holds the path.

## Tests

`Tests\TestCase` binds `Tests\Support\PrivateFiles\InMemoryPrivateFileStore` for every test, so no test reaches Cloudinary. It refuses like the real store and keeps images as it does, cleaned and upright: size, kind read from the bytes by the real detector, malformed folders and paths, a folder no visible media source claims (it asks the registry, so register your source in the test as the module does) and writes and releases while impersonating (it asks `ImpersonationContextInterface`; `$impersonating = true` forces it). A test that does not care about sources or impersonation turns those checks off explicitly with `$checksFolders = false` and `$checksImpersonation = false`. It keeps the files in `$files`, the released paths in `$released`, and `$unavailable` makes every call fail. `put()` adds a file as if stored earlier.

`Tests\Support\PrivateFiles\PrivateFileFixtures` writes small files of every kind (`pdfFixture()`, `xlsxFixture()`, `odsFixture()`, `fixture()` for CSV or anything else, and `jpegFixture()`, `pngFixture()` and `webpFixture()`, photos with a camera, a GPS position and the orientation you give; `assertNoImageMetadata()` checks that none of it is left) and deletes them in `removePrivateFileFixtures()`.

`InMemoryMediaCatalog::addPrivate()` adds a private file to the media catalog double.
