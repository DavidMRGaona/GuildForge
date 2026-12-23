<?php

declare(strict_types=1);

namespace Tests\Support\Privacy;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use InvalidArgumentException;
use Throwable;

/**
 * The retention policy for tests of the modules that read it (core#1056): every period starts at
 * its default; `with()` changes one, `disabled()` switches one off (only those that may be) and
 * `failing()` makes every read throw, a RetentionPolicyUnavailableException unless another failure
 * is given. Bind it in the container over RetentionPolicyInterface:
 *
 *     $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::GuestAnonymization));
 */
final class FakeRetentionPolicy implements RetentionPolicyInterface
{
    public int $calls = 0;

    /** @var array<string, RetentionPeriod|null> */
    private array $periods = [];

    private function __construct(private readonly ?Throwable $failure = null)
    {
        foreach (RetentionPeriodKey::cases() as $key) {
            $this->periods[$key->value] = new RetentionPeriod($key->defaultAmount(), $key->unit());
        }
    }

    public static function defaults(): self
    {
        return new self;
    }

    public static function failing(?Throwable $failure = null): self
    {
        return new self($failure ?? RetentionPolicyUnavailableException::unreadable());
    }

    /**
     * A period in the key's own unit (days or years); bounds are not checked, so a test can use 1.
     */
    public function with(RetentionPeriodKey $key, int $amount): self
    {
        $this->periods[$key->value] = new RetentionPeriod($amount, $key->unit());

        return $this;
    }

    public function disabled(RetentionPeriodKey $key): self
    {
        if (! $key->canBeDisabled()) {
            throw new InvalidArgumentException("The retention period {$key->value} cannot be switched off.");
        }

        $this->periods[$key->value] = null;

        return $this;
    }

    public function period(RetentionPeriodKey $key): ?RetentionPeriod
    {
        $this->calls++;

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return $this->periods[$key->value];
    }

    public function guestAnonymization(): ?RetentionPeriod
    {
        return $this->period(RetentionPeriodKey::GuestAnonymization);
    }

    public function accountInactivity(): ?RetentionPeriod
    {
        return $this->period(RetentionPeriodKey::AccountInactivity);
    }

    public function inactivityNotice(): RetentionPeriod
    {
        return $this->required(RetentionPeriodKey::InactivityNotice);
    }

    public function deletionGrace(): RetentionPeriod
    {
        return $this->required(RetentionPeriodKey::DeletionGrace);
    }

    public function formerMembers(): RetentionPeriod
    {
        // As on a site: only period() can say that it is off
        return $this->period(RetentionPeriodKey::FormerMembers) ?? throw RetentionPolicyUnavailableException::switchedOff();
    }

    private function required(RetentionPeriodKey $key): RetentionPeriod
    {
        return $this->period($key) ?? throw new InvalidArgumentException("The retention period {$key->value} cannot be off.");
    }
}
