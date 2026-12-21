<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences\Rules;

use App\Application\Mail\Contracts\MailDeliveryRuleInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Domain\Mail\Enums\MailDelivery;
use App\Infrastructure\Mail\Preferences\EffectiveMailDelivery;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * Holds back an optional mail whose category the person turned off, or never turned on when its
 * mail is off by default (core#1071).
 */
final readonly class CategoryPreferenceRule implements MailDeliveryRuleInterface
{
    public function __construct(
        private EffectiveMailDelivery $deliveries,
    ) {}

    public function allows(object $user, MailCategoryDTO $category, ?MailSubjectDTO $subject = null): bool
    {
        return ! $user instanceof UserModel || $this->deliveries->forUser($user, $category) !== MailDelivery::None;
    }
}
