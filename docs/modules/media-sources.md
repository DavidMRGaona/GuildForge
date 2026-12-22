# Media sources

The panel media library (**Contenido → Biblioteca de medios**) lists the images stored in the shared media storage and shows which records use them, so that files nobody uses can be found and deleted. This page explains how a module tells the library which of its records use stored files. For the rest of the module SDK, see the [module development guide](./README.md).

## How it works

- Modules only register **media usage sources**. The core copies every use a source reports into an index of usages and works out the status of each file from it: in use, recent, unused or unknown origin.
- A file is **unused** only when no source uses it and it was uploaded more than 7 days ago (`MediaFileStatusRule::GRACE_DAYS`). Inside that margin it is **recent**.
- A file whose folder no active source claims has an **unknown origin** («Origen desconocido») and is never deleted.
- Images are **hidden by default** (core ≥ the release with #837): the library shows a file's thumbnail only when every source that claims its folder implements `ShowsMediaPreviews` and the index is up to date with every source that claims or uses it ([Showing previews](#showing-previews)). Files of unknown origin and of sources without it are listed with a placeholder.
- **Private files** (core ≥ the release with #1015), stored through the private file store ([Private files](./private-files.md)), are listed and kept like any other file, but always concealed: named «Documento privado», never drawn, opened, offered for reuse or given an address, whatever the sources that claim them declare. The index keeps how each file is delivered (`media_files.delivery_type`, `upload` or `private`), the catalog lists public images and private files, and every lookup and deletion names the delivery type, since Cloudinary answers «not found» for a private file asked for as a public one.
- Deletion is off until the installation sets `MEDIA_LIBRARY_DELETE_ENABLED=true`, and it needs the permission `media.delete`, which is not granted to any role by default (the `media.view_any` permission, suggested for editors, only shows the library). Before each deletion the service checks the file again against the live sources, not the index, and keeps the file when any check fails.
- The core sources (`EventMediaSource`, `ArticleMediaSource`, `GalleryPhotoMediaSource`, `HeroSlideMediaSource`, `SiteSettingsMediaSource` in `app/Filament/Media/Sources/`), `AvatarMediaSource` and `ProfileBannerMediaSource` follow the rules below and are the best examples.
- `ProfileBannerMediaSource` (type `core.profile-banner`, «Banners de perfil», role «Banner», core ≥ the release with #743) claims `profiles/banners/`, where the owners of public profiles upload their banners (`profiles/banners/<Y>/<m>/<uuid>.<ext>`), and counts each profile's banner as used. Usages are titled with the public name (never the account name) or the profile's address, and have no edit link: only the owner changes a banner, from the profile.
- `ProposalImageMediaSource` (type `core.proposal-images`, «Propuestas desde la web», core ≥ the release with #841) claims `events/proposals/` and `articles/proposals/` (`ProposalType::imageFolder()`), where the web proposal forms store their images (`<type>/proposals/<Y>/<m>/<uuid>.<ext>`), and which `EventMediaSource` and `ArticleMediaSource` leave out of their claim. It gives no usages of its own (those sources report every record, whatever folder its image is in) and declares `ConcealsUnusedMediaFiles`, so an unused image of a draft never shows ([Concealing unused files](#concealing-unused-files)).
- `ArticleTextImageMediaSource` (type `core.article-text-images`, «Textos de artículos», core ≥ the release with #838) claims `articles/content/`, the editor images of the articles' texts. The web editor stores there too (`POST /editor/imagenes/articulos`, the only upload route of the web editor), where members write the articles they propose, so an unused image may come from a draft only its author saw. Like `ProposalImageMediaSource` (core#841), it gives no usages of its own (`RichTextMediaSource` reads every article text) and declares `ConcealsUnusedMediaFiles`: used images show, unused ones are concealed, and both are deleted alike.
- `RichTextMediaSource` (type `rich_text`, «Textos», role «En el texto») reads the core rich texts: event descriptions, article contents, the body of the site's own guides, the legal texts and the «Nosotros» history. Every delivery URL of this site in them (in `src`, `href` or `srcset`, or as bare text, with or without transformation and version) counts as a use, whatever folder the file lives in. It claims the editor folders of those texts that only the panel uploads to and no other source claims (core ≥ the release with #838): `events/content/`, `knowledge/content/` and `legal/content/` (`RichTextMediaSource::CLAIMED_ORIGINS`; `about/content/` and `footer/content/` belong to `SiteSettingsMediaSource` and `FooterMediaSource`). Their files show their thumbnails, count as unused once no text names them and can be deleted like any other. In `usesFile()` it reads the legal texts and the history from the settings table (`getStored()`), never from the settings cache, which may lag behind a save.

Requirement: set `requires.core` in `module.json` to the core release that introduces the media library (3.53.0), for instance `^3.53`; otherwise an older core does not know `registerMediaSources()` and the module's files would show as unknown origin (and stay undeletable).

## The contract

A source implements `App\Application\Media\Contracts\MediaUsageSourceInterface`:

| Method | Returns |
|--------|---------|
| `type()` | Stable identifier of the source, prefixed with the module (`<module>.<things>`, such as `gametables.tables`) and unique across every source. Stored with each usage: never rename it |
| `label()` | Plural, user-facing name of the origin («Partidas»), translated |
| `folders()` | The folders the source claims, each **with a trailing slash** (`game-tables/`; a campaigns source of the same module claims `campaigns/`) |
| `excludedSubfolders()` | Subfolders of the claimed folders the source does not claim, relative to each folder and with a trailing slash; `[]` when there are none |
| `hidden()` | `true` only for sources whose files must not be listed (avatars); their files can never be deleted |
| `usages()` | Every use of a file, as an `iterable<MediaUsageDTO>` |
| `usagesFor(string $recordId)` | The uses of one record, or `[]` when it does not exist |
| `usesFile(MediaFileId $file)` | Whether any record uses the file right now |
| `editUrl(string $recordId, object $user)` | Where this person can edit the record, or `null` |

`MediaUsageDTO` carries `storedPath` (the value as stored, in any form the file id resolver understands), `recordId`, `role` (what the file is for, translated, such as «Imagen»), `title` (the record's name) and, last and optional, `hidden` (`false` by default, core ≥ the release with #830).

### Showing previews

The library hides every image unless whoever knows where it comes from says it may be seen (core ≥ the release with #837). A file shows its thumbnail, its preview, «Abrir original» and «Copiar URL», and can be chosen in «Elegir de la biblioteca», only when all of these hold:

1. a visible, active source wins its folder (the longest matching one, as for the status);
2. **every** visible, active source that claims the file implements the marker interface `App\Application\Media\Contracts\ShowsMediaPreviews` (no methods), not only the one that wins: two sources claiming the same folder, or a parent folder and a nested one that does not exclude it, must both declare it;
3. none of its usages is hidden ([Hiding one usage](#hiding-one-usage));
4. the index is up to date with every source that claims the file **and** every source that has a usage of it (one that does not claim the file, such as `RichTextMediaSource` for an image of another folder pasted in a text, included): its last sync did not fail, no refresh of one of its records failed since its last good sync ([Keeping the index up to date](#keeping-the-index-up-to-date), core#844), and it ran with the source as it is now. «As it is now» is a fingerprint of the class, the marker and the version of its code: the module's installed version, or the core's (`VERSION`) for core sources. A usage whose type has no active source now (a disabled module) is never up to date.

Anything else is **concealed**, with the same placeholder as a hidden usage (below): files of unknown origin, files a source without the marker claims, files of a source whose `hidden()` throws, and files with a claiming source or a usage whose source is not up to date. Whether a source shows its previews is decided per claiming source, not per usage, so the unused files of a shown folder keep their thumbnail: they are what gets reviewed before deleting (unless a claiming source conceals them: [Concealing unused files](#concealing-unused-files)). It is worked out when the page is read, from the sources active now and the outcome of each one's last sync (`MediaSourceSyncState`, setting `media_library_source_syncs`): a new release of a source, with the same class or another, conceals its files until its rows have been written by that release.

**A new release takes effect only after the next sync.** Rows indexed by an older release carry its `hidden` flags, so until the source is synced again its images stay concealed: right after declaring the marker, or after any update. A sync during which the module's version changes does not count. Enabling or updating a module queues a sync (`SyncMediaLibraryOnModuleChange`); if one is already running the new one is dropped, so the files stay concealed until the next (by hand with «Actualizar», or the daily one). After deploying a new core version, run `php artisan media:sync` ([Deployment guide](../deployment-guide.md)). Declare the marker and hide the private usages in the same release: the first sync with the marker must already hide them.

**To show your module's thumbnails again**, once every image of its folders may be seen by whoever opens the library, declare the marker on each source that claims them:

```php
final class TableMediaSource extends EloquentColumnMediaSource implements ReleasesMediaThroughCoreInterface, ShowsMediaPreviews
```

Do not declare it on a source that also stores private images (hidden or pending posts, private categories, hidden profiles, drafts only their author sees) unless those usages are hidden; mask their titles too when the title gives the record away. Until a module declares it, its images show the placeholder and are not offered for reuse; nothing else changes. Every core source with folders declares it, and hides what only some people may see:

- `EventMediaSource`, `ArticleMediaSource` and the event and article texts of `RichTextMediaSource` hide the usages of a proposal draft never submitted (`proposal_status` draft and no `submitted_at`, `HasProposalReview::isUnsubmittedProposal()`), titled «Propuesta sin enviar» and without an edit link: until then it is its author's alone (`HidesUnsubmittedProposals`). Submitting or withdrawing saves the model, so its usages are refreshed;
- the guide texts of `RichTextMediaSource` hide the usages of a site guide with any condition (permissions, capabilities, association membership, modules, or conditions that cannot be read): only some people read it, and whoever opens the library may not be one of them (core#838);
- `ProfileBannerMediaSource` hides the banner of a profile not every member may see (visibility `association` or `hidden`, no public name, deactivated account).

`RichTextMediaSource` declares the marker too: its folders hold the editor images of texts written in the panel, and those of a draft never submitted are hidden through its usages.

### Concealing unused files

Hiding usages covers a file while a private record uses it. Once its last usage is gone, the file is unused, and unused files of a shown folder keep their thumbnail. For some sources an unused file may still be private (core ≥ the release with #843). The forum is the example:

- the images of a thread deleted from a members-only category, or from a campaign's cast, lose their usages as soon as it is deleted;
- so do those of a message deleted and purged after 30 days;
- images uploaded while writing a message in a private category that is never sent never had a usage;
- the replaced portrait of a non-player character with a spoiler, or that of a deleted character, is left behind.

Such a source also implements the marker interface `App\Application\Media\Contracts\ConcealsUnusedMediaFiles` (no methods), beside `ShowsMediaPreviews`:

```php
final class PostMediaSource implements MediaUsageSourceInterface, ReleasesMediaThroughCoreInterface, ShowsMediaPreviews, ConcealsUnusedMediaFiles
```

When **any** visible, active source claiming a file implements it (winning the folder or not, as for `ShowsMediaPreviews`), a file of that folder **without any usage** in the index is concealed (the placeholder, «Imagen oculta») and never offered in «Elegir de la biblioteca». So a parent folder whose source declares it also conceals the unused files of the nested folders other modules claim inside it, unless it excludes them (`excludedSubfolders()`). Files with usages follow [Showing previews](#showing-previews) and [Hiding one usage](#hiding-one-usage) as before. Nothing else changes: an unused file is still listed, counted, selectable and deleted once the 7-day grace period is over. It is worked out when the page is read (`EloquentMediaLibraryQuery::conceals()` and `applyReusable()`), so it needs no sync of its own.

Do not declare it on sources whose unused files are reviewed before deleting and may be seen (events, galleries, hero slides): the library would stop showing what it is there to show. Give the private uploads a folder of their own instead, as the core does for the web proposal forms (core#841): they store their images in `events/proposals/` and `articles/proposals/`, which `EventMediaSource` and `ArticleMediaSource` exclude and `ProposalImageMediaSource` (`core.proposal-images`) claims. That source declares the marker and gives no usages of its own: the events and articles sources still report every record, whatever folder its image is in. So the image of a save the service refused, or a draft's image that could not be released, never shows, while the unused files of the panel's folders keep their thumbnail. A save the service refuses also releases the image it uploaded at once. It is the only core source that declares it.

### Hiding one usage

`hidden: true` keeps the image of one usage out of sight while its file stays in an ordinary folder: the badge of a secret achievement, say. Hiding a whole source (`hidden()`) is not the same: its files are never listed and never deleted.

```php
yield new MediaUsageDTO($record->badge, (string) $record->id, __('achievements::media.badge'), $title, hidden: $record->is_secret);
```

A source built on `EloquentColumnMediaSource` overrides `isHidden(Model $record)` instead ([below](#eloquentcolumnmediasource)).

When any usage of a file is hidden (stored in `media_usages.is_hidden`), or the file is concealed for any other reason ([Showing previews](#showing-previews)), the media library:

- draws a placeholder instead of the thumbnail in the grid, the list, «Ver detalles» and the details panel, does not offer «Abrir original» or «Copiar URL», and titles the details «Imagen oculta» instead of the file name;
- keeps listing the file, its size, its folder and every usage with the title the source gives: mask the title yourself when it gives the secret away;
- never names it by its id: the details heading, the delete dialog and the deletion notice call it «Imagen oculta», and so does «Borrados» once it is deleted, which also leaves out who deleted it («Por —»: it would tell who held a draft) (whether it was concealed is stored with the deletion, `media_deletions.is_hidden`; a file deleted before it was indexed is judged without usages);
- never offers the file in «Elegir de la biblioteca»; a file chosen there and concealed before the form is saved is refused with «Esta imagen ya no se puede elegir».

A file shared by a shown usage and a hidden one is hidden for both. If a source gives the same usage (file, record and role) twice, it is hidden when any copy is.

This keeps the team that manages the library from seeing a secret by accident; it is not access control. The library is only for `media.view_any`, the file is still public in Cloudinary, and its id can still be read from the page (the delete dialog, for instance), so anyone determined could build its address. Never rely on it for an image that must not be public.

Deletion does not change: the file is in use while any usage exists (hidden or not), and once the last one is gone it is deleted like any other. The flag only follows the source on the next sync or refresh of the record, so publish the change (`MediaIndexerInterface::refresh()`, or let the observer do it) when a record stops being secret.

### Rules

1. **Prefix the type with the module.** The registry keeps the first source registered for a type and skips (and logs) any later one; whichever registers first, a duplicate type is a broken source, and while one exists the library refuses to delete any file. A module type called `events` would collide with the core events.
2. **Claim your own folders, with a trailing slash.** `game-tables/` matches `game-tables/2026/11/a.jpg` but not `game-tables-old/a.jpg`. A file belongs to the source with the longest matching folder. A source with an empty folder claims nothing.
3. **Leave `content/` to the sources that read rich text.** Images uploaded from the editor into a record's text go to a `content/` subfolder of the claimed folder; `EloquentColumnMediaSource` excludes it (`['content/']`), so the source that reads the text can claim it without fighting the column source (in the core, `RichTextMediaSource` claims `events/content/` next to `EventMediaSource`, and `ArticleTextImageMediaSource` claims `articles/content/` next to `ArticleMediaSource`). Until one claims it, those files have an unknown origin and are never deleted (the editor and the folder: [Editor images](./editor-images.md)).
4. **Read your rich text too.** A URL of this site pasted into a module's text protects the file only when a source of the module reads that text. Ask `App\Application\Media\Services\MediaUrlExtractorInterface::fileIdsIn()` for the files a text names (it finds every delivery URL of this site and throws when the text cannot be read; [Editor images](./editor-images.md#4-reading-the-urls-in-a-text)); in `usesFile()`, prefilter with `App\Infrastructure\Media\Sources\StoredMediaIdPrefilter::likeClause()` and confirm in PHP. `RichTextMediaSource` is the example.
5. **Count soft-deleted records.** A trashed record can be restored, and its image must still count as used. `EloquentColumnMediaSource` already queries with trashed records.
6. **`usesFile()` must be exact and live.** It answers from the module's own tables, not from the index. The deletion service asks every active source, even one that does not claim the file's folder, because a record may point at a file outside its own folders.
7. **`usages()` must chunk** (`lazyById()` or `chunkById()`, yielding one usage at a time): it runs on every sync.
8. **`editUrl()` is decided for the given user.** Return `null` when the person cannot edit the record (check the policy or the permission with `Gate::forUser($user)`), never a link they would be refused. The library shows the link only when it is not `null`.
9. **Ids that are not valid for the source return empty results.** With PostgreSQL a malformed uuid in a query throws, so check the shape first (`Str::isUuid()`).

## `EloquentColumnMediaSource`

For a model that keeps one stored image path in one column, extend `App\Infrastructure\Media\Sources\EloquentColumnMediaSource` and implement only what is specific:

```php
final class TableMediaSource extends EloquentColumnMediaSource
{
    public function type(): string { return 'gametables.tables'; }

    public function label(): string { return __('game-tables::media.sources.tables'); }

    public function folders(): array { return ['game-tables/']; }

    protected function modelClass(): string { return TableModel::class; }

    protected function column(): string { return 'image_public_id'; }

    protected function role(): string { return __('game-tables::media.roles.image'); }

    protected function titleOf(Model $record): string { return (string) $record->getAttribute('title'); }

    protected function editUrlOf(Model $record, object $user): ?string
    {
        return Gate::forUser($user)->allows('update', $record)
            ? TableResource::getUrl('edit', ['record' => $record])
            : null;
    }
}
```

The base class implements `usages()`, `usagesFor()`, `usesFile()` (a prefiltered query confirmed with the resolver), `editUrl()` and `hidden()` (`false`), and includes soft-deleted records. To keep the image of some records out of sight ([Hiding one usage](#hiding-one-usage)), override `isHidden()` (`false` by default):

```php
protected function isHidden(Model $record): bool { return (bool) $record->getAttribute('is_secret'); }
```
 A source that keeps several files, a list of photos or paths inside rich text implements the interface directly.

## Registering

Return the classes from `registerMediaSources()` in the module's service provider:

```php
public function registerMediaSources(): array
{
    return [TableMediaSource::class];
}
```

The core registers them when the module loads, with the module's name; a disabled module does not register its sources.

## Keeping the index up to date

The index is rewritten only when something asks for it. Attach `App\Infrastructure\Media\Observers\RefreshMediaUsagesObserver` to the module's models as model event listeners, from the provider's `boot()`:

```php
$observer = new RefreshMediaUsagesObserver(
    'gametables.tables',
    static fn (Model $model): array => [(string) $model->getKey()],
);

TableModel::saved($observer->saved(...));
TableModel::deleted($observer->deleted(...));
```

The closure returns the ids, as the source knows them, of the records the saved model feeds (return `[]` to do nothing: models saved very often should refresh only when a relevant attribute changed). A refresh is queued after the transaction commits, reads the record again (a deleted record has no usages) and never fails the save: anything that goes wrong is logged. The nightly `media:sync` settles whatever the observers missed.

You can also call `MediaIndexerInterface::refresh($type, $recordId)` directly.

A refresh that is lost leaves its type out of date (core#844): when the observer cannot work out the records to refresh, the refresh cannot be queued (also at commit time: it is queued once the caller's transaction commits, and a refused push never reaches the caller), the source throws while reading the record, the source cannot be built in the process that runs it, or the job never finishes (a timeout or a worker that died), the type is recorded as failed, as a failed sync would leave it. Until then the library shows the files it claims or uses as «Imagen oculta» and never offers them to reuse, since the row may still say what the source no longer does (a usage that became hidden). A refresh that works afterwards does not bring the type back, because it knows nothing about the other records; only the next sync that reads the source completely does, and only if no refresh of the type failed while it ran. A refresh whose rows were written but whose files could not be looked up in the catalog is not a failure: the files are settled by the next sync and the type stays up to date. Other types are never affected. `media:forget-source` drops the failure and the fingerprint of the type it forgets (core#853), so only a complete sync that does not fail counts it as up to date again. Code of its own that cannot even call `refresh()` can record the loss with `MediaSourceSyncState::markLost($type)`, which never throws.

## Commands

| Command | What it does |
|---------|--------------|
| `media:sync` | Reconciles the index with the stored files and with the usages of every active source. Runs daily, and is also queued whenever a module is enabled, disabled, updated or uninstalled, so a module's files are not shown as unused until the night. A source that fails is reported and its rows are left as they were; the file listing adds or removes files only when it was read completely. Only a complete run updates «Última reconciliación»; any other is stored as the last failed one, and the page warns while it is the newest |
| `media:forget-source {type} [--force]` | Deletes the usage rows of a type that no active source owns and whose module is no longer installed, with its refresh failure and its sync fingerprint: until a complete sync reads the source again (a module installed again, even with the same version and its data kept), its files stay concealed. A type without rows only loses its fingerprint. It drops the fingerprint first and deletes nothing when that fails; a refresh failure that cannot be dropped ends the command with an error and only keeps the type concealed |
| `media:strip-metadata [--apply] [--force] [--folder=] [--limit=] [--pause=250] [--recheck]` | Removes EXIF (GPS included), IPTC, XMP and comments from the JPEG, PNG and WebP files already stored (core#962). Without `--apply` it only reports how many files have metadata, by top-level folder, and writes nothing down. See [Image metadata](#image-metadata) |

## Image metadata

Every image written to the `images` disk goes through `ImageOptimizationServiceInterface::optimize()`, which stores JPEG, PNG and WebP files **without EXIF (GPS position included), IPTC, XMP and comments**, also when the optimization is turned off or skipped (small or animated files), keeping the ICC colour profile (core#962). The type is read from the bytes, never from the name. The metadata segments or chunks are cut out of the file, so the picture is not encoded again; only a still image stored turned or mirrored (EXIF orientation other than 1) is set upright first and encoded again (a lossless WebP stays lossless). What is left is then read strictly (`ImageStructure`): when anything but the picture and its colour profile remains, or the structure cannot be followed, a still image is encoded again by the driver and read once more, so a file the decoders accept never keeps its metadata. JPEG files also lose JFIF thumbnails and whatever follows the end of the image (gain maps, depth maps, motion videos). A colour profile is copied onto an image encoded again only when both are RGB. SVG, ICO, GIF and any other type keep their bytes. An image that cannot be cleaned is refused, never stored as uploaded ([below](#images-that-are-refused)). Modules get this for free as long as they write through the disk; code that uploads to Cloudinary by other means must call `optimize()` first. Images handed to the private file store (core#1025) go through the same cleaning but are refused as soon as something in them is not understood, without encoding them again ([Private files](./private-files.md#images)).

### Images that are refused

Since core#1096 `optimize()` throws `App\Domain\Media\Exceptions\UploadedImageRefusedException` instead of handing back an image it could not clean, and nothing is uploaded. It carries a `reason` and `userMessage()`, never the file's contents or name:

| `UploadedImageRefusal` | When |
|---|---|
| `Unreadable` | A file with the signature of a JPEG, PNG, WebP or GIF that holds no picture that can be read, or an animation with something not understood (encoding it again would lose its frames) |
| `TooManyPixels` | More than 64 megapixels in a JPEG or 25 in any other image (`UploadedImageRules`), read from the headers before decoding. The canvas an image asks for and every frame of one that is not an animation count too |

Decoding takes memory in proportion to the pixels, whatever the file weighs. A JPEG is decoded near the size it is stored with (`ReducedImageDecoder`), so a photo of 48 megapixels takes some 160 to 260 MB instead of 640 to 1150. This needs Imagick and the optimization on. With GD, or when a photo stored turned is not optimized, the limit of a JPEG is 25 megapixels too.

- **Forms say it on the field.** `AcceptedImageFormat` and every panel `FileUpload` that takes images check it before saving. A web request with its own rules for the format adds `new StorableImage` after them. What only storing the image finds out reaches the field too, in panel fields, in editors set up with `EditorImages::configure()` and in web requests with an uploaded file.
- **Code that calls `optimize()` or writes to the `images` disk by itself** (an importer, a queued job) catches the exception and goes on without the image, or shows `userMessage()`. Never store the original instead.

### Formats

**Only the formats the site can clean are taken (core#968).** HEIC, HEIF, AVIF, TIFF and BMP keep their metadata (the image driver may not read them), so no image field takes them: every image upload takes JPEG, PNG, WebP and GIF (`App\Domain\Media\UploadedImageFormats::IMAGES`), logos add SVG (`LOGOS`) and favicons take PNG, ICO and SVG (`FAVICONS`). The type is read from the bytes on the server, so a HEIC named `foto.jpg` is refused too, with a message that names the formats taken. A phone's browser converts its HEIC photos to JPEG when uploading; a computer's file is refused until it is exported as JPEG.

- **Panel fields**: Filament's `->image()` already does it, in the core and in modules, with nothing to change: the core binds `FileUpload` to `App\Filament\Forms\Components\CleanImageFileUpload`, whose `image()` tells the browser the concrete list (JPEG, PNG, WebP and GIF), and checks every uploaded image's bytes on the server (`ImageUploads::guard()`, registered for every `FileUpload`). A field with its own list after `->image()` (`acceptedFileTypes([...])`) keeps it, within `UploadedImageFormats::ANYWHERE`: anything else is refused, and the message names the formats of that field. For logos and favicons use `->tap(ImageUploads::logos(...))` or `favicons(...)` (`App\Filament\Forms\ImageUploads`), after `image()`, `acceptedFileTypes()` and `avatar()` (it calls `image()`, which only names the concrete list under the core's binding); messages already set on the field, `MediaLibraryPicker::attachTo()`'s included, are kept and never evaluated early, so it may go before or after `attachTo()`. A module field that used to take SVG through `->image()` no longer takes new ones (logos and favicons excepted); files already stored keep working. Never write `image/*` by hand in `acceptedFileTypes()`: the server still refuses what it cannot clean, but the browser is told any image. The binding covers `FileUpload` itself only: a subclass of it (a plugin's or a module's) still tells the browser `image/*` from `image()`, though the server still guards it; give such a field `ImageUploads::images(...)`. An SVG is taken (logos, favicons) when its root element is `svg` and the type detector reads it as SVG or XML; one the detector reads as plain text (a comment before the root element, say) or written as `<svg:svg>` may be refused: export it as a plain SVG.
- **iPhone**: iOS Safari hands the page a JPEG instead of the camera's or the photo library's HEIC only when the file input names concrete types. Never `image/*` and never `image/heic` in an `accept` attribute (panel or web); the core's `imageFileInputs.spec.ts` checks the web's own inputs.
- **Files already stored** are never checked again: the rule only reads files uploaded in that request, so an SVG event image from before keeps working when the form is saved without changing it.
- **Web requests**: validate with `new AcceptedImageFormat(UploadedImageFormats::IMAGES)` (or the list the field takes) instead of Laravel's `image` rule, which takes BMP, or `mimes`/`mimetypes` lists of your own.
- **The library picker** offers a field that takes any image only JPEG, PNG, WebP and GIF files; an AVIF already in the library stays where it is used.

Files stored before core#962 keep their metadata until `php artisan media:strip-metadata --apply` runs:

- **Back up first.** It replaces files in place: with `--apply` each file that had something to remove is uploaded again at the same public id with `overwrite` and `invalidate`, so every URL keeps working and the CDN drops its cached copies, but the earlier bytes are gone. Run it first without `--apply` to see how many files and which folders it would touch. With `--apply` it asks for confirmation, naming the Cloudinary cloud and the prefix, unless `--force` or `--no-interaction` is given.
- **What it reads.** The files the catalog lists under the site's prefix (it refuses an empty prefix and an impersonation), only images whose format is JPEG, PNG or WebP. Each original is downloaded from the versioned delivery URL of the listing (the CDN, not the Admin API). A download whose size is not the one the listing gave, or that is not an image the command cleans (an account delivering a transformed copy, a proxy answering with a page), counts as failed and is never taken as clean.
- **What it does with each file.** The same as with a new upload: a still image with something not understood is encoded again, and one that cannot be cleaned (a damaged file, an animation with something odd, a photo of more than 25 megapixels that would have to be decoded) counts as failed and is left as it is, never deleted. Files checked by a version before core#1096 are checked again.
- **Before each upload.** The cleaned image must be readable with the size of the original (width and height swapped for orientations 5 to 8), and the file is looked up again: one deleted or replaced since the listing is left alone and counted apart. Output gives counts and top-level folders only; the log names a failed file by a short hash of its id, never by name or position.
- **Resuming.** With `--apply`, each file checked is remembered in the cache by its size and upload time, so `--limit=<n>` runs and interrupted runs go on where they stopped. A report without `--apply` writes nothing down. `--recheck` checks every file again. Losing the cache only costs downloading the files again: a cleaned file has nothing left to remove and is not uploaded twice.
- **Limits.** It pauses `--pause` milliseconds between files (250 by default) and tries a download, lookup or upload that may pass (rate limits, network or server errors) twice more, after 2 and 10 seconds; a refusal that will not change (a missing file, an empty prefix) is not tried again. A file that still fails is counted, logged and tried again on the next run; the command then ends with an error.
- **Side effects.** A file uploaded again gets a new upload date in Cloudinary: an unused one shows as «Reciente» in the library for the next 7 days, and the next `media:sync` records its new size.

## Disabling or uninstalling a module

The usage rows a source wrote stay in the index when its module is disabled or uninstalled. They are **kept on purpose**: the module's files then count as used by an inactive source and are refused for deletion («lo usaba un módulo que ahora no está activo»), because nobody can say whether the module will come back.

- Enabling the module again makes its source active, and its rows are rewritten on the next sync.
- When the module is gone for good, run `php artisan media:forget-source <type>` for each of its types. It refuses a type that still belongs to an active source, and a type whose rows belong to a module that is still installed (disabled modules included): uninstall the module first. After that, its files count as unused (or as unknown origin if no source claims their folder).

## Failing closed

The library refuses to delete any file while a registered source cannot be built or reports a type already taken by another source (the duplicate is skipped and logged). It would not know whether that source uses the file. The problem is logged once per class; fix the source (or the duplicated type) and deletion works again. A source whose `hidden()` throws is treated as hidden.

## Choosing a file from the library in module fields

A panel image field can offer «Elegir de la biblioteca»: the person picks a file already in the library, and the record points to the same file instead of uploading it again. A chosen file is therefore **shared** between records, and no code may delete it by hand any more.

Requirement: `requires.core` must allow the core release that brings the picker (the one after 3.53.0, with core#480); with an older core the classes below do not exist.

### 1. Release files through the core, never delete them

When a record lets go of a file (it is replaced, cleared, or the record is deleted), hand it to the core instead of deleting it:

- Models that use `App\Infrastructure\Persistence\Eloquent\Concerns\DeletesCloudinaryImages` already do: since core#480 the trait releases the old file after the save commits. A soft delete releases nothing (core#1087): the file goes when the record is deleted for good.
- Anything else calls `App\Application\Media\Services\MediaFileReleaserInterface::release($storedPath)` after it has saved the new value. A queued check deletes the file only if no active source uses it right now (the same live checks as the library, without the 7-day grace period or the deletion switch) and records it in the deletions log as automatic. Any doubt keeps the file, which then shows as unused.

A release waits for the open transaction to commit; with none open it runs at once. A page whose save writes several records with image fields (a repeater of photos, for instance) must run in one transaction, or a record written later in the same save that chose the released file would find it gone. On a Filament page: `protected ?bool $hasDatabaseTransactions = true;`, as the core resource pages with image fields do.

Never call `Storage::disk('images')->delete()` on a file of a claimed folder.

### 2. Mark the source

Once no code of the module deletes files of its folders by hand, the source implements the marker interface `App\Application\Media\Contracts\ReleasesMediaThroughCoreInterface` (no methods):

```php
final class TableMediaSource extends EloquentColumnMediaSource implements ReleasesMediaThroughCoreInterface
```

Only files whose folder is claimed by an active, visible source with the marker, and that the library shows (`ShowsMediaPreviews`, no hidden usage: [Showing previews](#showing-previews)), are offered by the picker or accepted when a form is saved. The action itself only needs the marker on the field's own folder. Files of an unmarked source, of a disabled module or of unknown origin are never offered, so a record of another module cannot end up sharing a file this module would delete. Do not add the marker before step 1 is done everywhere in the module.

### 3. Attach the picker to the field

```php
use App\Filament\Forms\Components\MediaLibraryPicker;

MediaLibraryPicker::attachTo(
    FileUpload::make('image_public_id')
        ->image()
        ->disk('images')
        ->directory(fn (): string => 'game-tables/'.now()->format('Y/m'))
        ->maxSize(2048),
)
```

`attachTo()` adds the hint action `chooseFromLibrary` (`MediaLibraryPicker::ACTION`) and Filament's `preventFilePathTampering()`. The action shows only to people with `media.view_any`, and only when a marked source claims the field's `directory()`. Saving accepts the record's own path, or a reusable file of the library that the field accepts. Any other path, a forged one included, fails validation. A chosen file that was deleted meanwhile fails with «La imagen elegida ya no está en la biblioteca».

- The picker offers only files that match the field's `acceptedFileTypes()` (any image with just `->image()`) and `maxSize()`. A field's own upload rules never reach a chosen file, so add anything else as `constrain`, a closure over the `media_files` query used both to list and to validate:

  ```php
  MediaLibraryPicker::attachTo($field, constrain: fn (Builder $query): Builder => $query->where('media_files.width', '>=', 1200));
  ```

  A field that only accepts files the module itself produced (sanitized SVGs, for instance) can restrict the picker to its own folder this way, or simply not attach it.
- On a page without a record (a settings page), pass `storedPaths: fn (): array => [...]` with the values the fields hold now. Filament only accepts the record's original paths on its own, so without them a stored file that is not in the index yet would fail validation.
- Never attach it to fields of hidden sources (avatars).
