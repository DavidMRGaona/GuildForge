<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\TemplateDiffDTO;

/**
 * The privacy policy template and what a site has done about it (core#1061).
 *
 * The text a site saved is its own and nothing here ever rewrites it. The version a text is based
 * on and the version whose notice was dismissed are written only by the server, from the code's
 * version, never from a form.
 */
interface PrivacyPolicyTemplateInterface
{
    /**
     * The version of the template in the code.
     */
    public function currentVersion(): int;

    /**
     * The template's text, labels and placeholders as written.
     */
    public function content(): string;

    /**
     * Whether the page offers the newer template: the site has saved a text, it does not hold the
     * current version and nobody dismissed it. A text saved before there were versions counts as
     * based on none, so it is offered too. A failure to read answers false (no notice).
     */
    public function newerTemplateAvailable(): bool;

    /**
     * «Mantener mi texto»: the notice of the current version is not offered again.
     */
    public function dismissCurrentVersion(): void;

    /**
     * The saved text is now based on the current version (the template was applied and saved).
     */
    public function markCurrentVersionApplied(): void;

    /**
     * The saved text is an old one brought back from the history, so it is based on no version and nothing was
     * dismissed for it: the page offers the newer template again.
     */
    public function forgetAppliedVersion(): void;

    /**
     * Whether a text says the same as the template, ignoring formatting and links.
     */
    public function sameWordsAsTemplate(string $html): bool;

    /**
     * A fingerprint of the saved text and the version it is based on, as stored now. A page keeps
     * the one it read when it opened and refuses to save when it no longer matches.
     */
    public function storedState(): string;

    /**
     * The saved text against the template, both with the retention labels filled in (what the
     * public page would say). Never throws.
     */
    public function diffWithSavedText(): TemplateDiffDTO;
}
