<?php

declare(strict_types=1);

namespace App\Domain\PrivateFiles;

/**
 * Why the private file store refused a call (core#1015). Asking again with the same input gets the same answer.
 */
enum PrivateFileRefusal: string
{
    /** The file is larger than the module's maximum */
    case TooLarge = 'too_large';
    /** The bytes are none of the kinds the module takes (a macro-enabled workbook, say) */
    case KindNotAccepted = 'kind_not_accepted';
    /** The file is empty or cannot be read */
    case Unreadable = 'unreadable';
    /** An image that is damaged, or whose metadata cannot be removed for sure (core#1025) */
    case UnreadableImage = 'unreadable_image';
    /** A photo stored turned with more pixels than the site can set upright (core#1025) */
    case TooManyPixels = 'too_many_pixels';
    /** A photo within the module's maximum that goes over it once it is set upright (core#1025) */
    case TooLargeOnceUpright = 'too_large_once_upright';
    /** The folder is malformed or no media source claims it */
    case FolderNotClaimed = 'folder_not_claimed';
    /** The path is not one the store gives */
    case InvalidPath = 'invalid_path';
    /** No storage prefix: the store would not be scoped to the site */
    case EmptyPrefix = 'empty_prefix';
    /** Writes and deletions are refused while impersonating, in both modes */
    case Impersonating = 'impersonating';
}
