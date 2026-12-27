<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\History;

use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\DTOs\PrivacyPolicyStateDTO;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Infrastructure\Legal\PrivacyPolicyKeys;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Services\LegalPageService;
use Illuminate\Support\Str;

final readonly class LegalTextStore implements LegalTextStoreInterface
{
    public function read(bool $lock = false): array
    {
        return $this->readKeys($this->keys(), $lock);
    }

    public function readForSave(): array
    {
        $keys = $this->keys();
        $now = now();

        // A site that never saved a text has no rows to lock: they are created empty first, so two first saves at
        // once wait for each other. An existing row is left as it is
        foreach ($keys as $key) {
            SettingModel::query()->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'key' => $key,
                'value' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $this->readKeys($keys, true);
    }

    public function privacyPolicy(): PrivacyPolicyStateDTO
    {
        return $this->policyFrom(SettingModel::query()->whereIn('key', PrivacyPolicyKeys::SHOWN)->pluck('value', 'key')->all());
    }

    /**
     * @param  array<array-key, mixed>  $rows
     */
    private function policyFrom(array $rows): PrivacyPolicyStateDTO
    {
        $value = static fn (string $key): ?string => isset($rows[$key]) ? (string) $rows[$key] : null;

        return PrivacyPolicyStateDTO::fromStored(
            $value(PrivacyPolicyKeys::MODE),
            $value(PrivacyPolicyKeys::OWN_TEXT),
            $value(PrivacyPolicyKeys::APPLIED_TEXT),
            $value(PrivacyPolicyKeys::ADDENDUM),
            $value(PrivacyPolicyKeys::PUBLISHED),
        );
    }

    /**
     * @return list<string>
     */
    private function keys(): array
    {
        $keys = [];

        foreach (LegalPageService::LEGAL_PAGES as $page) {
            $keys[] = $page['prefix'].'content';
            $keys[] = $page['prefix'].'published';
        }

        return array_values(array_unique([...$keys, ...PrivacyPolicyKeys::SHOWN]));
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, LegalPageSnapshotDTO>
     */
    private function readKeys(array $keys, bool $lock): array
    {
        // Always in the same order, so two transactions that lock them never wait for each other
        $query = SettingModel::query()->whereIn('key', $keys)->orderBy('key');

        if ($lock) {
            $query->lockForUpdate();
        }

        $rows = $query->pluck('value', 'key')->all();
        $texts = [];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            $texts[$slug] = new LegalPageSnapshotDTO(
                (string) ($rows[$page['prefix'].'content'] ?? ''),
                in_array((string) ($rows[$page['prefix'].'published'] ?? ''), ['1', 'true'], true),
            );
        }

        // The privacy policy is its own text or the assembled one, as its mode says
        $texts[PrivacyPolicyKeys::SLUG] = $this->policyFrom($rows)->inForce();

        return $texts;
    }
}
