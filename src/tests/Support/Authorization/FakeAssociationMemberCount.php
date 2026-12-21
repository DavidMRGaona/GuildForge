<?php

declare(strict_types=1);

namespace Tests\Support\Authorization;

use App\Application\Authorization\DTOs\AssociationMemberCountDTO;
use App\Application\Authorization\Services\AssociationMemberCountInterface;
use App\Domain\Authorization\Enums\AssociationMemberCountSource;
use Throwable;

/**
 * The association member count for tests of the modules that show it (core#1017): answers the
 * result it was given, or throws the failure it was given (an AssociationMemberCountUnavailableException
 * for the real case), and counts how often it was asked. Bind it in the container over
 * AssociationMemberCountInterface.
 */
final class FakeAssociationMemberCount implements AssociationMemberCountInterface
{
    public int $calls = 0;

    public AssociationMemberCountDTO $result;

    public function __construct(
        ?AssociationMemberCountDTO $result = null,
        public ?Throwable $failure = null,
    ) {
        $this->result = $result ?? AssociationMemberCountDTO::counted(0, AssociationMemberCountSource::Role);
    }

    public static function counted(int $count, AssociationMemberCountSource $source = AssociationMemberCountSource::Role): self
    {
        return new self(AssociationMemberCountDTO::counted($count, $source));
    }

    public static function notConfigured(): self
    {
        return new self(AssociationMemberCountDTO::notConfigured());
    }

    public static function failing(Throwable $failure): self
    {
        return new self(failure: $failure);
    }

    public function current(): AssociationMemberCountDTO
    {
        $this->calls++;

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return $this->result;
    }
}
