<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal;

/**
 * The settings that keep the privacy policy (core#1286). The mode and what was applied are written only by the
 * server, never taken from a form as they come.
 */
final class PrivacyPolicyKeys
{
    public const string SLUG = 'politica-de-privacidad';

    /** The text of the association's own */
    public const string OWN_TEXT = 'legal_privacy_content';

    public const string PUBLISHED = 'legal_privacy_published';

    /** PrivacyPolicyMode, or nothing when nobody chose */
    public const string MODE = 'legal_privacy_mode';

    /** The last assembled policy applied, labels unfilled */
    public const string APPLIED_TEXT = 'legal_privacy_applied';

    /** The section of the association at the end of the assembled policy */
    public const string ADDENDUM = 'legal_privacy_addendum';

    /** What the applied policy was made of (AppliedPolicyRecord): no text */
    public const string APPLIED_RECORD = 'legal_privacy_applied_record';

    /** What the last check found that the applied policy no longer fits (AppliedPolicyReviewNotes): no text */
    public const string REVIEW = 'legal_privacy_review';

    /** The changes somebody put aside, keeping the applied policy */
    public const string REVIEW_KEPT = 'legal_privacy_review_kept';

    /** The ones that decide what the page shows */
    public const array SHOWN = [self::OWN_TEXT, self::PUBLISHED, self::MODE, self::APPLIED_TEXT, self::ADDENDUM];
}
