<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Legal;

use App\Application\Legal\Contracts\AbstractPrivacyPolicyPieces;
use App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface;
use App\Application\Legal\DTOs\PolicyCategoryDTO;
use App\Application\Legal\DTOs\PolicyLineDTO;
use App\Application\Legal\DTOs\PolicyListItemDTO;
use App\Application\Legal\DTOs\PolicyUseDTO;
use App\Domain\Legal\Enums\PolicyListSlot;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Legal\Pieces\PiecesBuilder;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PiecesBuilderTest extends TestCase
{
    /**
     * Any of them is something said, however little: only a class with none at all is refused (core#1312).
     */
    #[TestWith(['uses'])]
    #[TestWith(['categories'])]
    #[TestWith(['retention'])]
    #[TestWith(['recipients'])]
    #[TestWith(['transfers'])]
    #[TestWith(['leaving'])]
    #[TestWith(['listItems'])]
    public function test_a_class_with_a_single_list_says_something(string $list): void
    {
        $class = $this->only($list);

        $pieces = (new PiecesBuilder(new Container))->check('forum', [$class::class => static fn (): PrivacyPolicyPiecesInterface => $class]);

        $this->assertSame([$list => 1], array_filter([
            'uses' => count($pieces->uses),
            'categories' => count($pieces->categories),
            'retention' => count($pieces->retention),
            'recipients' => count($pieces->recipients),
            'transfers' => count($pieces->transfers),
            'leaving' => count($pieces->leaving),
            'listItems' => count($pieces->listItems),
        ]));
    }

    private function only(string $list): PrivacyPolicyPiecesInterface
    {
        return new class($list) extends AbstractPrivacyPolicyPieces
        {
            public function __construct(private readonly string $list) {}

            public function uses(): array
            {
                return $this->list === 'uses' ? [new PolicyUseDTO('forum.posts', 'Foro', 'Lo que escribe.', 'Contrato.', [PersonalDataLegalBasis::Contract], 'No.', 'Siempre.')] : [];
            }

            public function categories(): array
            {
                return $this->list === 'categories' ? [new PolicyCategoryDTO('Datos del foro', 'Mensajes.')] : [];
            }

            public function retention(): array
            {
                return $this->list === 'retention' ? [new PolicyLineDTO('<strong>Foro:</strong> Siempre.')] : [];
            }

            public function recipients(): array
            {
                return $this->line('recipients');
            }

            public function transfers(): array
            {
                return $this->line('transfers');
            }

            public function leaving(): array
            {
                return $this->line('leaving');
            }

            public function listItems(): array
            {
                return $this->list === 'listItems' ? [new PolicyListItemDTO(PolicyListSlot::Written, 'publicaciones')] : [];
            }

            /**
             * @return list<PolicyLineDTO>
             */
            private function line(string $list): array
            {
                return $this->list === $list ? [new PolicyLineDTO('Algo que se lee.')] : [];
            }
        };
    }
}
