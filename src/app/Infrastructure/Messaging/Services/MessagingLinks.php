<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Services;

use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Messaging\Services\MessagingLinksInterface;
use App\Application\Messaging\Services\MessagingSettingsServiceInterface;
use App\Domain\Activity\ActivityIdentifierRule;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserProfileModel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class MessagingLinks implements MessagingLinksInterface
{
    public function __construct(
        private RecipientRule $rule,
        private MessagingSettingsServiceInterface $settings,
        private ImpersonationContextInterface $impersonation,
    ) {}

    public function startUrlsFor(Authenticatable $viewer, array $userIds): array
    {
        $links = array_fill_keys($userIds, null);
        if (! $viewer instanceof UserModel || $this->impersonation->isActive() || $userIds === []) {
            return $links;
        }

        try {
            $openTo = $this->settings->openTo();
            if ($this->rule->writerRefusal($viewer, $openTo) !== null) {
                return $links;
            }

            /** @var array<string, string> $byNormalised normalised id => id given */
            $byNormalised = [];
            foreach (array_slice($userIds, 0, self::MAX_IDS) as $id) {
                $normalised = ActivityIdentifierRule::userId($id);
                if ($normalised !== null && $normalised !== strtolower((string) $viewer->id)) {
                    $byNormalised[$normalised] = $id;
                }
            }

            $eligible = $this->rule->eligibleAmong($viewer, array_keys($byNormalised), $openTo);
            $handles = $eligible === [] ? [] : UserProfileModel::query()->whereIn('user_id', $eligible)->pluck('handle', 'user_id')->all();

            foreach ($handles as $userId => $handle) {
                $given = $byNormalised[strtolower((string) $userId)] ?? null;
                if ($given !== null && is_string($handle)) {
                    $links[$given] = '/mensajes/nueva?para='.rawurlencode($handle);
                }
            }

            return $links;
        } catch (Throwable $exception) {
            Log::warning('Message links could not be worked out.', ['user_id' => (string) $viewer->id, 'exception' => $exception::class]);

            return array_fill_keys($userIds, null);
        }
    }
}
