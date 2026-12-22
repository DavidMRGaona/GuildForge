<?php

declare(strict_types=1);

namespace App\Infrastructure\Mail\Preferences;

use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Mail\DTOs\MailPreferenceDTO;
use App\Application\Mail\DTOs\MailPreferenceSectionDTO;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\Mail\Services\MailCategoryRegistryInterface;
use App\Application\Mail\Services\MailPreferenceServiceInterface;
use App\Domain\Mail\Enums\MailDelivery;
use App\Domain\Mail\Exceptions\MailPreferenceNotEditableException;
use App\Domain\Mail\Repositories\MailPreferenceRepositoryInterface;
use App\Domain\SiteNotifications\Repositories\SiteNotificationPreferenceRepositoryInterface;
use App\Domain\ValueObjects\UserId;
use App\Domain\WebPush\Repositories\WebPushPreferenceRepositoryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use InvalidArgumentException;

final readonly class MailPreferenceService implements MailPreferenceServiceInterface
{
    public function __construct(
        private MailCategoryRegistryInterface $categories,
        private MailPreferenceRepositoryInterface $preferences,
        private EffectiveMailDelivery $deliveries,
        private MailDeliveryCheck $check,
        private SiteNotificationPreferenceRepositoryInterface $sitePreferences,
        private WebPushPreferenceRepositoryInterface $pushPreferences,
    ) {}

    public function sectionsFor(object $user): array
    {
        if (! $user instanceof UserModel) {
            return [];
        }

        $userId = UserId::fromString($user->id);
        $choices = $this->deliveries->choicesOf($user);
        $siteDisabled = $this->sitePreferences->disabledFor($userId);
        $pushEnabled = $this->pushPreferences->enabledFor($userId);

        /** @var array<string, list<MailPreferenceDTO>> $sections */
        $sections = [];
        /** @var array<string, string> $icons */
        $icons = [];
        foreach ($this->categories->all() as $category) {
            if (! $this->isVisibleTo($category, $user)) {
                continue;
            }

            if ($category->icon !== null && ! isset($icons[$category->section])) {
                $icons[$category->section] = $category->icon;
            }

            $delivery = $this->deliveries->decide($category, $choices);

            $sections[$category->section][] = new MailPreferenceDTO(
                key: $category->key,
                label: $this->translate($category->label),
                description: $this->translate($category->description),
                mandatory: $category->isMandatory(),
                mandatoryReason: $category->mandatoryReason === null ? null : $this->translate($category->mandatoryReason),
                enabled: $delivery !== MailDelivery::None,
                digestible: $this->offersDigest($category),
                delivery: $delivery->value,
                mail: $category->mail,
                site: $category->site,
                siteEnabled: $category->site && ($category->isMandatory() || ! in_array($category->key, $siteDisabled, true)),
                pushEnabled: $category->site && ! $category->isMandatory() && in_array($category->key, $pushEnabled, true),
                pushSuggested: $category->pushSuggested && ! $category->isMandatory(),
            );
        }

        $result = [];
        foreach ($sections as $section => $preferences) {
            $result[] = new MailPreferenceSectionDTO(key: $section, label: $this->translate($section), categories: $preferences, icon: $icons[$section] ?? null);
        }

        return $result;
    }

    public function update(object $user, array $changes): void
    {
        if (! $user instanceof UserModel) {
            throw new InvalidArgumentException('Only accounts have mail preferences.');
        }

        foreach ($changes as $key => $choice) {
            $key = (string) $key;
            $category = $this->categories->find($key);

            if (! $category instanceof MailCategoryDTO) {
                throw MailPreferenceNotEditableException::unknown($key);
            }

            if (! $category->mail) {
                throw MailPreferenceNotEditableException::notByMail($key);
            }

            if ($category->isMandatory()) {
                throw MailPreferenceNotEditableException::mandatory($key);
            }

            if (! $this->isVisibleTo($category, $user)) {
                throw MailPreferenceNotEditableException::notVisible($key);
            }

            if ($choice === MailDelivery::Digest && ! $this->offersDigest($category)) {
                throw MailPreferenceNotEditableException::notDigestible($key);
            }
        }

        if ($changes !== []) {
            $this->preferences->save(UserId::fromString($user->id), $changes);
        }
    }

    public function receives(object $user, MailCategoryDTO $category, ?MailSubjectDTO $subject = null): bool
    {
        return $this->check->ask($user, $category, $subject) === MailDeliveryAnswer::Deliver;
    }

    private function offersDigest(MailCategoryDTO $category): bool
    {
        return $category->digestible && ! $category->isMandatory();
    }

    private function isVisibleTo(MailCategoryDTO $category, UserModel $user): bool
    {
        return MailCategoryAudience::includes($category, $user);
    }

    private function translate(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : $key;
    }
}
