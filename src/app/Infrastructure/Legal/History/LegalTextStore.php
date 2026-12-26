<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\History;

use App\Application\Legal\DTOs\LegalPageSnapshotDTO;
use App\Application\Legal\Services\LegalTextStoreInterface;
use App\Infrastructure\Persistence\Eloquent\Models\SettingModel;
use App\Infrastructure\Services\LegalPageService;

final readonly class LegalTextStore implements LegalTextStoreInterface
{
    public function read(bool $lock = false): array
    {
        $keys = [];

        foreach (LegalPageService::LEGAL_PAGES as $page) {
            $keys[] = $page['prefix'].'content';
            $keys[] = $page['prefix'].'published';
        }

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
