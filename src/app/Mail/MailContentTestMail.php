<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;

/**
 * The test of an editable mail (core#1005): the preview the person editing sees, sent to their own
 * address right away, with sample data only and a subject that says it is a test.
 */
final class MailContentTestMail extends Mailable
{
    public function __construct(
        private readonly string $previewHtml,
        string $subject,
    ) {
        $this->subject(__('filament.mail_content.test_subject_prefix').$subject);
    }

    public function content(): Content
    {
        return new Content(htmlString: $this->previewHtml);
    }
}
