<?php

declare(strict_types=1);

namespace App\Domain\Legal\Enums;

/**
 * Why a template was not applied, or its notice not put aside (core#1307). Nothing was changed.
 */
enum LegalTemplateRefusal: string
{
    /** The box that says the text is replaced was not ticked */
    case NotAccepted = 'not_accepted';

    /** The template is not the one the person was looking at: the site was updated meanwhile */
    case TemplateChanged = 'template_changed';
}
