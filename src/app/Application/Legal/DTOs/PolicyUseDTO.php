<?php

declare(strict_types=1);

namespace App\Application\Legal\DTOs;

use App\Domain\Legal\Text\PolicyText;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;
use InvalidArgumentException;

/**
 * One use of personal data a module explains in the privacy policy (core#1278): a block of section 5 with
 * what is kept and what for, on what basis, whether it is obligatory and for how long. What the template
 * has today for a use, and nothing else.
 */
final readonly class PolicyUseDTO
{
    public const int MAX_TITLE_LENGTH = 80;

    public const int MAX_TEXT_LENGTH = 1500;

    public const int DEFAULT_ORDER = 100;

    /**
     * @param  string  $key  `<module>.<thing>`, the module's own, and the same for ever: what a notice compares by
     * @param  string  $data  «Datos y finalidad»: the data, and what for
     * @param  string  $legalBasis  «Base legal»: the article and the reason, as the person reads them
     * @param  list<PersonalDataLegalBasis>  $legalBases  the bases the text above relies on, so a test can check them against the module's personal data sources
     * @param  string  $mandatory  «Obligatorio»
     * @param  string  $retention  «Conservación», retention labels allowed
     * @param  int  $order  uses are read by order, then by key
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $data,
        public string $legalBasis,
        public array $legalBases,
        public string $mandatory,
        public string $retention,
        public int $order = self::DEFAULT_ORDER,
    ) {
        if (! SiteBlockKey::tryFrom($key) instanceof SiteBlockKey) {
            throw new InvalidArgumentException('A policy use needs a key like <module>.<thing>.');
        }

        PolicyText::plain($title, self::MAX_TITLE_LENGTH, 'The title of a policy use');
        PolicyText::inline($data, self::MAX_TEXT_LENGTH, 'The data of a policy use');
        PolicyText::inline($legalBasis, self::MAX_TEXT_LENGTH, 'The legal basis of a policy use');
        PolicyText::inline($mandatory, self::MAX_TEXT_LENGTH, 'The obligation of a policy use');
        PolicyText::inline($retention, self::MAX_TEXT_LENGTH, 'The retention of a policy use');

        // The types are not enforced on what a module builds
        if ($legalBases === [] || ! array_is_list($legalBases)) { // @phpstan-ignore function.alreadyNarrowedType
            throw new InvalidArgumentException('A policy use names the legal bases it relies on.');
        }

        foreach ($legalBases as $basis) {
            if (! $basis instanceof PersonalDataLegalBasis) { // @phpstan-ignore instanceof.alwaysTrue
                throw new InvalidArgumentException('A legal basis is a PersonalDataLegalBasis.');
            }
        }
    }

    public function owner(): string
    {
        return (SiteBlockKey::tryFrom($this->key) ?? throw new InvalidArgumentException('Invalid key.'))->owner();
    }
}
