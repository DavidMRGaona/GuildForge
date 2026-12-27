<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\History;

use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\Services\LegalTextStoreInterface;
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

        return $keys;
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

        $rows = $query->pluck('value', 'key');
        $texts = [];

        foreach (LegalPageService::LEGAL_PAGES as $slug => $page) {
            $texts[$slug] = new LegalPageSnapshotDTO(
                (string) ($rows[$page['prefix'].'content'] ?? ''),
                in_array((string) ($rows[$page['prefix'].'published'] ?? ''), ['1', 'true'], true),
            );
        }

        return $texts;
    }
}
