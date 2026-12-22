<?php

declare(strict_types=1);

namespace App\Domain\PrivateFiles;

/**
 * Limits of the private file store (core#1015).
 */
final class PrivateFileRules
{
    /** Largest file any module may store: the upload limit of Cloudinary's free plan */
    public const int MAX_BYTES = 10 * 1024 * 1024;

    /**
     * Largest photo the site sets upright, which means decoding it whole (some 700 MB at 24 megapixels). An
     * upright photo is never decoded and has no limit but its size (core#1025)
     */
    public const int MAX_TURNED_PIXELS = 25_000_000;

    /** How long the signed address the server reads a file with stays valid */
    public const int READ_URL_SECONDS = 300;

    /** Longest name a download gets, extension excluded */
    public const int DOWNLOAD_NAME_LENGTH = 120;

    /**
     * A folder of a module: lower-case segments of letters, digits, hyphens and underscores, each followed by
     * a slash (`transparency/documents/`).
     */
    public const string FOLDER_PATTERN = '#\A(?:[a-z0-9][a-z0-9_-]*/)+\z#';

    /** A stored file: its folder and the random id the store gave it */
    public const string PATH_PATTERN = '#\A(?:[a-z0-9][a-z0-9_-]*/)+[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z#';

    public static function isFolder(string $folder): bool
    {
        return preg_match(self::FOLDER_PATTERN, $folder) === 1;
    }

    public static function isPath(string $path): bool
    {
        return preg_match(self::PATH_PATTERN, $path) === 1;
    }
}
