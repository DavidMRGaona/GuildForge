<?php

declare(strict_types=1);

namespace Tests\Support\Legal;

use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\Services\PrivacyPolicyPiecesReaderInterface;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\Services\PersonalDataSourceRegistryInterface;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\Legal\Text\PolicyEnumeration;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Modules\ModuleLoader;

/**
 * What the privacy policy pieces of a module must do (core#1278). Extend PrivacyPolicyPiecesTestCase, which
 * enables the module before each test, or use this trait with a test that boots the module itself and
 * implements privacyPolicyPiecesOwner(). Methods start with `test_policy_pieces_` so they never clash with
 * the class's own.
 *
 * A module with a period of its own written in a text (90 days, 12 months) checks the figure against the
 * constant that does the work:
 *
 *     $this->assertPolicyPiecesStatePeriod(Cleanup::DAYS, 'días');
 */
trait PrivacyPolicyPiecesContractTests
{
    /** The module that registers the pieces */
    abstract protected function privacyPolicyPiecesOwner(): string;

    /**
     * What the module says, read as the core reads it. Fails when the module is unreadable.
     */
    protected function policyPieces(): PolicyPiecesDTO
    {
        $this->app->forgetScopedInstances();
        $set = $this->app->make(PrivacyPolicyPiecesReaderInterface::class)->read();
        $owner = $this->privacyPolicyPiecesOwner();

        $this->assertNotContains($owner, $set->unreadable, 'The pieces of '.$owner.' cannot be used: see the warning "privacy_pieces" in the log (a text too long, markup, a key that is not the module\'s, a repeated key, a class that throws, or pieces together with keepsNoPersonalData()).');

        $pieces = $set->forModule($owner);
        $this->assertNotNull($pieces, $owner.' registers no privacy policy pieces: override registerPrivacyPolicyPieces() (or say keepsNoPersonalData() if it keeps nothing about people).');

        return $pieces;
    }

    /**
     * Every text the module offers, in the order of the policy.
     *
     * @return list<string>
     */
    protected function policyPiecesTexts(): array
    {
        $pieces = $this->policyPieces();
        $texts = [];

        foreach ($pieces->uses as $use) {
            $texts[] = $use->title;
            $texts[] = $use->data;
            $texts[] = $use->legalBasis;
            $texts[] = $use->mandatory;
            $texts[] = $use->retention;
        }

        foreach ($pieces->categories as $category) {
            $texts[] = $category->label;
            $texts[] = $category->text;
        }

        foreach ([$pieces->retention, $pieces->recipients, $pieces->transfers, $pieces->leaving] as $lines) {
            foreach ($lines as $line) {
                $texts[] = $line->text;
            }
        }

        foreach ($pieces->listItems as $item) {
            $texts[] = $item->text;
        }

        return $texts;
    }

    public function test_policy_pieces_are_registered_and_valid(): void
    {
        $pieces = $this->policyPieces();

        $this->assertNotSame([], [...$pieces->uses, ...$pieces->categories, ...$pieces->retention, ...$pieces->recipients, ...$pieces->transfers, ...$pieces->leaving, ...$pieces->listItems], 'The pieces say nothing.');
    }

    public function test_policy_pieces_are_written_in_every_language_of_the_site(): void
    {
        $original = $this->app->getLocale();

        try {
            foreach (['es', 'en'] as $locale) {
                $this->app->setLocale($locale);

                foreach ($this->policyPiecesTexts() as $text) {
                    // What __() answers when a translation is missing: its key
                    $this->assertDoesNotMatchRegularExpression('/^[a-z0-9_-]+::?[a-z0-9_.-]+$/i', $text, 'A text of '.$this->privacyPolicyPiecesOwner().' is not translated to "'.$locale.'": '.$text);
                }
            }
        } finally {
            $this->app->setLocale($original);
        }
    }

    public function test_policy_pieces_join_well_in_every_slot_with_one_two_and_three_phrases(): void
    {
        foreach (PolicyListSlot::cases() as $slot) {
            $phrases = array_values(array_map(
                static fn ($item): string => $item->text,
                array_filter($this->policyPieces()->listItems, static fn ($item): bool => $item->slot === $slot),
            ));

            if ($phrases === []) {
                continue;
            }

            $own = $phrases[0];
            $this->assertSame($own, PolicyEnumeration::join([$own]));
            $this->assertSame('otra cosa y '.$own, PolicyEnumeration::join(['otra cosa', $own]));
            $this->assertSame('otra cosa, una más y '.$own, PolicyEnumeration::join(['otra cosa', 'una más', $own]));
            $this->assertSame($phrases, array_values(array_unique($phrases)), 'The module repeats a phrase in the slot '.$slot->value.'.');
        }
    }

    /**
     * Every basis a personal data source of the module declares is explained in a use, and the other way round.
     */
    public function test_policy_pieces_explain_the_legal_bases_of_the_personal_data_sources(): void
    {
        $owner = $this->privacyPolicyPiecesOwner();
        $declared = [];

        foreach ($this->app->make(PersonalDataSourceRegistryInterface::class)->all() as $registration) {
            if ($registration->module !== $owner) {
                continue;
            }

            $source = $this->app->make($registration->class);
            $this->assertInstanceOf(PersonalDataSourceInterface::class, $source);

            foreach ($source->describe() as $category) {
                $declared[$category->legalBasis->value][] = $registration->key.' ("'.$category->label.'")';
            }
        }

        if ($declared === []) {
            $this->addToAssertionCount(1);

            return;
        }

        $explained = [];

        foreach ($this->policyPieces()->uses as $use) {
            foreach ($use->legalBases as $basis) {
                $explained[$basis->value][] = $use->key;
            }
        }

        foreach ($declared as $basis => $where) {
            $this->assertArrayHasKey($basis, $explained, 'The personal data source '.implode(', ', $where).' declares the basis "'.PersonalDataLegalBasis::from($basis)->value.'" and no use of the policy relies on it. Add the basis to the use that explains it (legalBases) or correct the category.');
        }

        foreach ($explained as $basis => $uses) {
            $this->assertArrayHasKey($basis, $declared, 'The use '.implode(', ', $uses).' relies on the basis "'.$basis.'" and no category of the personal data sources of '.$owner.' declares it. Correct legalBases or the source.');
        }
    }

    /**
     * A period written in a text agrees with the constant that does the work. Pass the amount and the
     * unit as the text says it («90», «días»).
     */
    protected function assertPolicyPiecesStatePeriod(int $amount, string $unit): void
    {
        $this->assertMatchesRegularExpression(
            '/(?<![\d,.])'.preg_quote((string) $amount, '/').' '.preg_quote($unit, '/').'\b/u',
            implode("\n", $this->policyPiecesTexts()),
            'The code uses '.$amount.' '.$unit.' and no text of the pieces of '.$this->privacyPolicyPiecesOwner().' says it. Change the text, or the constant.',
        );
    }

    /**
     * The module is loaded as on a site (a test with its own base class that did not enable it).
     */
    protected function bootPrivacyPolicyPiecesModule(): void
    {
        $this->app->make(ModuleLoader::class)->boot();
    }
}
