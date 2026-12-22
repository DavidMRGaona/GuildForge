<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences;

use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Domain\Mail\Enums\MailDelivery;
use App\Domain\Mail\Repositories\MailPreferenceRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;

/**
 * How a person receives the mail of a category, from what they chose and what the category says
 * when they chose nothing. The only place that decides it (core#1071): the profile, the delivery
 * and the daily digest all ask here, so what the profile shows is what happens.
 *
 * It throws when the choices cannot be read; each caller knows what to do then.
 */
final readonly class EffectiveMailDelivery
{
    public function __construct(
        private MailPreferenceRepositoryInterface $preferences,
    ) {}

    public function forUser(UserModel $user, MailCategoryDTO $category): MailDelivery
    {
        return $this->decide($category, $this->choicesOf($user));
    }

    /**
     * @return array<string, MailDelivery> What the person chose, to decide many categories with one read.
     */
    public function choicesOf(UserModel $user): array
    {
        return $this->preferences->choicesFor(UserId::fromString($user->id));
    }

    /**
     * A digest choice stored for a category that is no longer digestible counts as «at once».
     *
     * @param  array<string, MailDelivery>  $choices
     */
    public function decide(MailCategoryDTO $category, array $choices): MailDelivery
    {
        if ($category->isMandatory()) {
            return MailDelivery::Immediate;
        }

        $choice = $choices[$category->key] ?? null;

        if (! $choice instanceof MailDelivery) {
            return $category->mailOffByDefault ? MailDelivery::None : MailDelivery::Immediate;
        }

        return $choice === MailDelivery::Digest && ! $category->digestible ? MailDelivery::Immediate : $choice;
    }
}
