<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Exceptions\InvalidPolicyPieceException;
use App\Domain\Legal\Text\PolicyText;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;

/**
 * One use of personal data a module explains in the privacy policy (core#1278): a block of section 5 with
 * what is kept and what for, on what basis, whether it is obligatory and for how long. What is particular to
 * the module: the blocks several modules share (registrations, repeated registrations, who manages what)
 * belong to the core and take the module's phrases in slots. Every text starts with a capital and ends with a
 * full stop. The texts are kept trimmed.
 */
final readonly class PolicyUseDTO
{
    public const int MAX_TITLE_LENGTH = 80;

    public const int MAX_TEXT_LENGTH = 1500;

    /** Inside the module: the core orders the modules and then each module's uses by this number */
    public const int DEFAULT_ORDER = 100;

    public string $title;

    public string $data;

    public string $legalBasis;

    public string $mandatory;

    public string $retention;

    /**
     * @param  string  $key  `<module>.<thing>`, the module's own, and the same for ever: what a notice compares by
     * @param  string  $data  «Datos y finalidad»: the data, and what for
     * @param  string  $legalBasis  «Base legal»: the article and the reason, as the person reads them
     * @param  list<PersonalDataLegalBasis>  $legalBases  the bases the text above relies on, checked against the module's personal data sources
     * @param  string  $mandatory  «Obligatorio»
     * @param  string  $retention  «Conservación», retention labels allowed
     * @param  int  $order  only among the uses of the same module
     */
    public function __construct(
        public string $key,
        string $title,
        string $data,
        string $legalBasis,
        public array $legalBases,
        string $mandatory,
        string $retention,
        public int $order = self::DEFAULT_ORDER,
    ) {
        if (! SiteBlockKey::tryFrom($key) instanceof SiteBlockKey) {
            throw new InvalidPolicyPieceException('A policy use needs a key like <module>.<thing>.');
        }

        $this->title = PolicyText::plain($title, self::MAX_TITLE_LENGTH, 'The title of the use '.$key);
        $this->data = PolicyText::inline($data, self::MAX_TEXT_LENGTH, 'The data of the use '.$key, sentence: true, allowAnnounced: true);
        $this->legalBasis = PolicyText::inline($legalBasis, self::MAX_TEXT_LENGTH, 'The legal basis of the use '.$key, sentence: true);
        $this->mandatory = PolicyText::inline($mandatory, self::MAX_TEXT_LENGTH, 'The obligation of the use '.$key, sentence: true);
        $this->retention = PolicyText::inline($retention, self::MAX_TEXT_LENGTH, 'The retention of the use '.$key, sentence: true);

        // The types are not enforced on what a module builds
        if ($legalBases === [] || ! array_is_list($legalBases)) { // @phpstan-ignore function.alreadyNarrowedType
            throw new InvalidPolicyPieceException('A policy use names the legal bases it relies on.');
        }

        foreach ($legalBases as $basis) {
            if (! $basis instanceof PersonalDataLegalBasis) { // @phpstan-ignore instanceof.alwaysTrue
                throw new InvalidPolicyPieceException('A legal basis is a PersonalDataLegalBasis.');
            }
        }
    }

    public function owner(): string
    {
        return (SiteBlockKey::tryFrom($this->key) ?? throw new InvalidPolicyPieceException('Invalid key.'))->owner();
    }
}
