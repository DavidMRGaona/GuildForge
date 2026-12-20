<?php

declare(strict_types=1);

namespace App\Application\Mail\Content\Services;

use App\Application\Mail\Content\DTOs\ResolvedMailContentDTO;

/**
 * What an editable mail asks for when it is built, in the queue worker (core#1005): the
 * association's content with the placeholders replaced by the given values. Never throws: on any
 * failure it answers «original», so the mail always goes out, with its module's text if need be.
 */
interface EditableMailContentInterface
{
    /**
     * @param  array<string, string|null>  $values  placeholder name => value (a link placeholder: an absolute URL)
     */
    public function for(string $key, array $values): ResolvedMailContentDTO;
}
