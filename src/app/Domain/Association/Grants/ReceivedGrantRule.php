<?php

declare(strict_types=1);

namespace App\Domain\Association\Grants;

/**
 * The rules a received grant must keep to be offered (core#1026), so a broken one can be found from
 * the log: the value is what the warning carries next to the grant's id.
 */
enum ReceivedGrantRule: string
{
    case UnstableId = 'unstable_id';
    /** Nobody gives it, once its text is cleaned: it may look blank and hold something invisible */
    case BlankGrantor = 'blank_grantor';
    /** The same of the call it is of */
    case BlankReference = 'blank_reference';
    case InvalidDay = 'invalid_day';
    case NothingAwarded = 'nothing_awarded';
    case NegativeAmount = 'negative_amount';
}
