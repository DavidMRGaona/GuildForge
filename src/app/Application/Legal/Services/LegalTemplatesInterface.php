<?php

declare(strict_types=1);

namespace App\Application\Legal\Services;

use App\Application\Legal\DTOs\LegalTemplateApplicationDTO;
use App\Application\Legal\DTOs\LegalTemplateStatusDTO;
use App\Domain\Legal\Enums\LegalTemplateRefusal;
use App\Domain\Legal\Exceptions\LegalHistoryNotWritableException;
use App\Domain\Legal\Exceptions\LegalTextChangedMeanwhileException;
use App\Domain\Legal\Exceptions\LegalTextNotReadableException;

/**
 * The templates of the legal notice, the cookie policy and the terms (core#1307). A site's text is its own: a newer
 * template is only told, and takes its place when somebody applies it. The privacy policy has modes of its own instead
 * (AssembledPolicyInterface) and no template here.
 */
interface LegalTemplatesInterface
{
    /**
     * @return list<string> the slugs of the pages that have a template
     */
    public function pages(): array;

    /**
     * The template of now, with its labels unfilled. Null for a page with none.
     */
    public function content(string $page): ?string;

    /**
     * What the stored text is next to the template, read from the table. Null for a page with no template.
     */
    public function status(string $page): ?LegalTemplateStatusDTO;

    /**
     * How many pages have a notice nobody has put aside. It reads the settings as every page of the panel does, so it
     * can be asked on each one.
     */
    public function notices(): int;

    /**
     * Puts the template in the place of the stored text. The text, the version it comes from and the history go in one
     * transaction, and the text it replaces is always left in the history. The switch is never touched.
     *
     * @param  int  $seenVersion  the version the person was looking at
     * @param  string  $seenText  LegalPageSnapshotDTO::fingerprint() of the page as it was when they opened it
     * @param  bool  $accepted  they ticked the box that says the text is replaced
     * @return LegalTemplateApplicationDTO the page as it was written, or why it was not
     *
     * @throws LegalTextChangedMeanwhileException somebody saved the page since they opened it
     * @throws LegalTextNotReadableException a datum the template uses cannot be read now
     * @throws LegalHistoryNotWritableException also while impersonating
     */
    public function apply(string $page, int $seenVersion, string $seenText, bool $accepted, ?string $actorId): LegalTemplateApplicationDTO;

    /**
     * Keeps the association's own text: the notice does not come back until there is another version of the template.
     *
     * @return LegalTemplateRefusal|null null when it was noted
     *
     * @throws LegalTextChangedMeanwhileException
     * @throws LegalHistoryNotWritableException while impersonating
     */
    public function keepOwnText(string $page, int $seenVersion, string $seenText, ?string $actorId): ?LegalTemplateRefusal;

    /**
     * Notes which template a text saved in the editor comes from. Called inside the transaction of the save.
     *
     * @param  string  $before  the stored text the save replaces
     * @param  string  $after  the text it leaves
     * @param  int|null  $offered  the version the editor offered, when the site had saved no text
     * @param  bool  $restored  the text came from an old version of the history, so what was noted says nothing of it
     */
    public function noteSaved(string $page, string $before, string $after, ?int $offered = null, bool $restored = false): void;
}
