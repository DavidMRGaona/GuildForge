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
    /** @var array<string, string> what each reason the reader gives means for whoever writes the pieces */
    private const array POLICY_PIECES_REASONS = [
        'contract' => 'the class does not implement PrivacyPolicyPiecesInterface',
        'build' => 'the class cannot be built or throws (the reader never tells why: run its methods)',
        'invalid' => 'a text or a key of a piece is not valid',
        'shape' => 'a list holds something that is not a piece, or is not a list',
        'owner' => 'a use has a key that does not start with the name of the module',
        'duplicate' => 'two uses have the same key',
        'too_many' => 'there are more pieces than the contract allows',
        'retention_label' => 'a line of retention does not start with its label in bold, «<strong>Label:</strong> text»',
        'empty' => 'the class says nothing: every list is empty (a module that keeps nothing about people says so with keepsNoPersonalData() and offers no class)',
        'contradiction' => 'the module offers pieces and keepsNoPersonalData() says it keeps nothing about people',
        'sources_contradiction' => 'keepsNoPersonalData() says the module keeps nothing about people and registerPersonalDataSources() offers sources: one of them is wrong',
        'hook' => 'registerPrivacyPolicyPieces(), keepsNoPersonalData() or registerPersonalDataSources() throws',
        'owner_conflict' => 'another module registers the same class',
    ];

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

        if (in_array($owner, $set->unreadable, true)) {
            $problem = $set->problems[$owner] ?? ['class' => '-', 'reason' => 'unknown'];
            $this->fail('The pieces of '.$owner.' cannot be used: '.(isset($problem['detail']) ? $problem['detail'].'. ' : (self::POLICY_PIECES_REASONS[$problem['reason']] ?? $problem['reason']).'.').($problem['class'] === '-' ? '' : ' Class '.$problem['class'].'.'));
        }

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

    public function test_policy_pieces_are_read_in_spanish_whatever_the_language_of_the_request(): void
    {
        $original = $this->app->getLocale();
        $fallback = $this->app->getFallbackLocale();

        try {
            $this->app->setLocale('es');
            $this->app->setFallbackLocale('es');
            $spanish = $this->policyPiecesTexts();

            $this->app->setLocale('en');
            $this->app->setFallbackLocale('en');

            $this->assertNotSame([], $spanish, 'The module says nothing.');
            $this->assertSame($spanish, $this->policyPiecesTexts(), 'The texts follow the language of the request: the pieces are written in Spanish, in their own class.');
        } finally {
            $this->app->setLocale($original);
            $this->app->setFallbackLocale($fallback);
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
            $quoted = preg_quote($own, '/');

            $this->assertSame($own, PolicyEnumeration::join([$own]));
            // «y» or «e», «o» or «u»: the word follows the sound of what comes next
            $this->assertMatchesRegularExpression('/^otra cosa (y|e) '.$quoted.'$/u', PolicyEnumeration::join(['otra cosa', $own]));
            $this->assertMatchesRegularExpression('/^otra cosa, una más (y|e) '.$quoted.'$/u', PolicyEnumeration::join(['otra cosa', 'una más', $own]));
            $this->assertSame($own, PolicyEnumeration::join([$own, $own]), 'A phrase said twice is said once.');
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
        $covered = [];

        foreach ($this->policyPieces()->uses as $use) {
            foreach ($use->legalBases as $basis) {
                $explained[$basis->value][] = $use->key;
            }
        }

        // The blocks of the core where the module puts its phrases explain their own bases
        foreach ($this->policyPieces()->listItems as $item) {
            foreach ($item->slot->coveredBases() as $basis) {
                $covered[$basis->value][] = $item->slot->value;
            }
        }

        foreach ($declared as $basis => $where) {
            $this->assertTrue(isset($explained[$basis]) || isset($covered[$basis]), 'The personal data source '.implode(', ', $where).' declares the basis "'.PersonalDataLegalBasis::from($basis)->value.'" and no use of the policy relies on it, nor a slot of the core that explains it. Add the basis to the use that explains it (legalBases), put a phrase in the slot of the core block that does, or correct the category.');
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
