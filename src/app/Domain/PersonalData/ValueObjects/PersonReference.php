<?php

declare(strict_types=1);

namespace App\Domain\PersonalData\ValueObjects;

use App\Domain\SiteBlocks\ValueObjects\SiteBlockKey;

/**
 * Somebody a stored text names (core#1152), told by an internal id: an account, or a record of a
 * module that identifies the person («tournaments.participant:<id>»), which is how a guest without
 * an account is told. Never by an email or a name, nor by a digest of them: only a UUID is taken.
 *
 * Making one never throws, since a notice must not be lost over it: an invalid one says so and keeps
 * nothing of what it was given. A guest's missing account is no mistake: it names nobody.
 */
final readonly class PersonReference
{
    /** The type of an account; every other type is «<module>.<thing>». */
    public const string ACCOUNT = 'core.account';

    /** The type, a colon and a UUID. */
    public const int MAX_LENGTH = SiteBlockKey::MAX_LENGTH + 37;

    private const string ID_PATTERN = '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';

    /**
     * @param  'type'|'id'|null  $problem  What was wrong with it, null when it is valid or absent.
     */
    private function __construct(
        private ?string $type,
        private ?string $id,
        public ?string $problem,
    ) {}

    /**
     * @param  string|null  $userId  Null for a guest, so a record's account goes in as it is: that
     *                               reference is absent, left out without a warning.
     */
    public static function account(?string $userId): self
    {
        return $userId === null ? new self(null, null, null) : self::of(self::ACCOUNT, $userId);
    }

    /**
     * @param  string  $type  What the record is, «<module>.<thing>» as site block keys are written.
     * @param  string  $id  The record's own id, a UUID.
     */
    public static function of(string $type, string $id): self
    {
        if (! SiteBlockKey::tryFrom($type) instanceof SiteBlockKey) {
            return new self(null, null, 'type');
        }

        $id = strtolower($id);

        return preg_match(self::ID_PATTERN, $id) === 1 ? new self($type, $id, null) : new self(null, null, 'id');
    }

    public function isValid(): bool
    {
        return $this->id !== null;
    }

    /** The account of somebody who has none: neither valid nor a mistake. */
    public function isAbsent(): bool
    {
        return $this->id === null && $this->problem === null;
    }

    /** As it is stored, «<type>:<id>»; null when it is not valid or absent. */
    public function value(): ?string
    {
        return $this->isValid() ? $this->type.':'.$this->id : null;
    }

    /** What it is, `core.account` for an account; null when it is not valid or absent. */
    public function type(): ?string
    {
        return $this->type;
    }

    /** The UUID, in lower case; null when it is not valid or absent. */
    public function id(): ?string
    {
        return $this->id;
    }

    /** The account it tells, null for a record of a module. */
    public function accountId(): ?string
    {
        return $this->type === self::ACCOUNT ? $this->id : null;
    }
}
