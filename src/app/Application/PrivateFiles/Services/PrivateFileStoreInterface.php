<?php

declare(strict_types=1);

namespace App\Application\PrivateFiles\Services;

use App\Application\PrivateFiles\DTOs\StoredPrivateFileDTO;
use App\Domain\PrivateFiles\Exceptions\PrivateFileRefusedException;
use App\Domain\PrivateFiles\Exceptions\PrivateFileUnavailableException;
use App\Domain\PrivateFiles\PrivateFileKind;
use App\Domain\PrivateFiles\PrivateFileRules;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;

/**
 * Files only some people may read (minutes, accounts, receipts), kept in Cloudinary as private resources
 * (core#1015). Nobody gets an address of the store: the site reads a file with an address signed for a few
 * minutes and hands it over itself (App\Http\Responses\PrivateFileResponder). Modules never call Cloudinary.
 *
 * Every file goes under a folder some media source of the module claims (docs/modules/media-sources.md), so
 * the media library lists and keeps it, without preview, address or original. Writes and releases are
 * refused while impersonating, in both modes: Cloudinary is outside the rolled back transaction.
 */
interface PrivateFileStoreInterface
{
    /**
     * Stores the file at $localPath under $folder with a random id; its name is not kept. The kind is read
     * from the bytes and must be one of $accepted; the size is checked before anything is sent.
     *
     * An image is not stored as it came (core#1025): a copy without its metadata is, encoded again when the
     * photo was turned. The size returned is the copy's; the file at $localPath is left as it was, metadata
     * included, for the caller to delete.
     *
     * @param  string  $folder  a folder a media source claims, with a trailing slash (`transparency/documents/`)
     * @param  list<PrivateFileKind>  $accepted  at least one
     * @param  int  $maxBytes  the module's maximum, at most PrivateFileRules::MAX_BYTES
     *
     * @throws InvalidArgumentException when $accepted is empty or $maxBytes is out of range
     * @throws PrivateFileRefusedException too large, of another kind, unreadable, an image that cannot be cleaned or set upright, folder not claimed, while impersonating
     * @throws PrivateFileUnavailableException the store could not be reached or did not take it
     *
     * @see PrivateFileRules::MAX_BYTES
     */
    public function store(string $localPath, string $folder, array $accepted, int $maxBytes): StoredPrivateFileDTO;

    /**
     * The stored bytes, read on the server with a signed address that expires in minutes. Allowed while
     * impersonating: reading changes nothing. Check who may read it before calling.
     *
     * @throws PrivateFileRefusedException a path the store never gives, or no prefix
     * @throws PrivateFileUnavailableException store unreachable or refusing, or a file it does not have (`$missing`)
     */
    public function open(string $path): StreamInterface;

    /**
     * Lets go of a file: once the caller's transaction commits, it is deleted if no media source uses it any
     * more, as the media library would. Call it when the record no longer names the file (deleted, or given
     * another file), inside the transaction that changes the record.
     *
     * @throws PrivateFileRefusedException a path the store never gives, while impersonating
     */
    public function release(string $path): void;
}
