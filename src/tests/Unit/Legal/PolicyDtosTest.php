<?php

declare(strict_types=1);

namespace Tests\Unit\Legal;

use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PolicyDtosTest extends TestCase
{
    #[Test]
    public function a_use_needs_its_own_shaped_key_and_every_part(): void
    {
        $use = $this->use();

        $this->assertSame('forum', $use->owner());

        foreach (['key' => 'sin punto', 'title' => '', 'data' => '<p>no</p>', 'legalBasis' => '', 'mandatory' => '', 'retention' => '{{otra}}'] as $field => $value) {
            try {
                $this->use([$field => $value]);
                $this->fail('A use with a bad '.$field.' was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function the_gap_of_what_is_announced_is_read_in_the_data_of_a_use_only(): void
    {
        $this->assertStringContainsString('{{anunciado}}', $this->use(['data' => 'Puede anunciar cuando {{anunciado}}.'])->data);

        $this->expectException(InvalidArgumentException::class);
        $this->use(['retention' => 'Cuando {{anunciado}}.']);
    }

    #[Test]
    public function a_phrase_of_a_slot_is_lower_case_without_a_full_stop(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PolicyListItemDTO(PolicyListSlot::Places, 'Mesas.');
    }

    #[Test]
    public function the_slots_have_their_common_phrase_in_each_language(): void
    {
        $this->assertSame('sus inscripciones', PolicyListSlot::Notes->commonPhrase());
        $this->assertSame('their registrations', PolicyListSlot::Notes->commonPhrase('en_GB'));
        $this->assertSame('inscripciones', PolicyListSlot::MandatoryNotices->commonPhrase());
        $this->assertNull(PolicyListSlot::Places->commonPhrase());
    }

    #[Test]
    public function a_use_names_the_legal_bases_it_relies_on(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->use(['legalBases' => []]);
    }

    #[Test]
    public function the_lengths_are_the_ones_of_the_contract(): void
    {
        $this->assertSame(PolicyUseDTO::MAX_TITLE_LENGTH, mb_strlen($this->use(['title' => str_repeat('a', PolicyUseDTO::MAX_TITLE_LENGTH)])->title));
        new PolicyLineDTO('A'.str_repeat('a', PolicyLineDTO::MAX_LENGTH - 2).'.');
        new PolicyListItemDTO(PolicyListSlot::Places, str_repeat('a', PolicyListItemDTO::MAX_LENGTH));
        new PolicyCategoryDTO(str_repeat('a', PolicyCategoryDTO::MAX_LABEL_LENGTH), 'Texto.');

        foreach ([
            fn () => $this->use(['title' => str_repeat('a', PolicyUseDTO::MAX_TITLE_LENGTH + 1)]),
            fn () => new PolicyLineDTO('A'.str_repeat('a', PolicyLineDTO::MAX_LENGTH).'.'),
            fn () => new PolicyListItemDTO(PolicyListSlot::Places, str_repeat('a', PolicyListItemDTO::MAX_LENGTH + 1)),
            fn () => new PolicyCategoryDTO('etiqueta', 'A'.str_repeat('a', PolicyCategoryDTO::MAX_TEXT_LENGTH).'.'),
        ] as $build) {
            try {
                $build();
                $this->fail('A text that is too long was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $change
     */
    private function use(array $change = []): PolicyUseDTO
    {
        return new PolicyUseDTO(...[
            'key' => 'forum.posts',
            'title' => 'Foro',
            'data' => 'Lo que usted escribe.',
            'legalBasis' => 'Ejecución del servicio (art. 6.1.b RGPD).',
            'legalBases' => [PersonalDataLegalBasis::Contract],
            'mandatory' => 'No.',
            'retention' => 'Mientras la cuenta esté activa.',
            ...$change,
        ]);
    }
}
