<?php

declare(strict_types=1);

namespace App\Infrastructure\Legal\Kept;

use App\Application\Legal\DTOs\KeptPolicyPiecesDTO;
use App\Application\Legal\DTOs\KeptPolicyPiecesSetDTO;
use App\Application\Legal\DTOs\PolicyPiecesDTO;
use App\Application\Legal\Services\KeptPolicyPiecesInterface;
use App\Domain\Modules\Exceptions\InvalidModuleVersionException;
use App\Domain\Modules\ValueObjects\ModuleVersion;
use App\Infrastructure\Legal\Pieces\PiecesBuilder;
use App\Infrastructure\Legal\Pieces\PiecesRefused;
use App\Infrastructure\Persistence\Eloquent\Models\KeptPolicyPiecesModel;
use App\Infrastructure\Support\DailyWarnings;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Throwable;

/**
 * See KeptPolicyPiecesInterface. In `kept_policy_pieces`, as JSON.
 */
final readonly class KeptPolicyPieces implements KeptPolicyPiecesInterface
{
    public const string WARNING_PREFIX = 'kept_policy_pieces:warned:';

    private PiecesBuilder $builder;

    private DailyWarnings $warnings;

    public function __construct(Container $container)
    {
        $this->builder = new PiecesBuilder($container);
        $this->warnings = new DailyWarnings(self::WARNING_PREFIX, static fn (): Cache => $container->make(Cache::class));
    }

    public function read(array $modules): KeptPolicyPiecesSetDTO
    {
        if ($modules === []) {
            return new KeptPolicyPiecesSetDTO([]);
        }

        $modules = array_values(array_unique($modules));
        sort($modules, SORT_STRING);

        try {
            $rows = KeptPolicyPiecesModel::query()->whereKey($modules)->orderBy('module')->get();
        } catch (Throwable $exception) {
            $this->warnings->warn('storage', 'The copies of what the modules said in the privacy policy cannot be read, so the policy is not complete.', ['exception' => $exception::class]);

            return new KeptPolicyPiecesSetDTO([], $modules);
        }

        $texts = [];
        $unreadable = [];

        foreach ($rows as $row) {
            try {
                $version = $this->version($row->version);
                $ran = $row->ran_version === null ? null : $this->version($row->ran_version);
                $pieces = $this->builder->check($row->module, [StoredPieces::class => static fn (): StoredPieces => StoredPieces::decode($row->pieces)]);
                $texts[$row->module] = new KeptPolicyPiecesDTO($pieces, $version, $ran);
            } catch (PiecesRefused $refused) {
                $unreadable[] = $row->module;
                $this->warnings->warn('copy|'.$row->module.'|'.$refused->reason, 'The copy of what a module said in the privacy policy cannot be used, so the policy is not complete.', ['module' => $row->module, 'reason' => $refused->reason]);
            }
        }

        return new KeptPolicyPiecesSetDTO($texts, $unreadable);
    }

    /**
     * Whether the copy is of the data that is there is decided by its versions, so they are not trusted either.
     *
     * @throws PiecesRefused
     */
    private function version(string $stored): string
    {
        try {
            return ModuleVersion::fromString($stored)->value();
        } catch (InvalidModuleVersionException) {
            throw new PiecesRefused(StoredPieces::class, 'version');
        }
    }

    /**
     * Naming the columns finds the table missing on any database, and a column missing (a deployment whose
     * migrations did not all run) only on PostgreSQL, the one of the sites: SQLite reads the quoted name of a
     * column it does not have as a text, and goes on.
     */
    public function assertAvailable(): void
    {
        KeptPolicyPiecesModel::query()->toBase()->select('module', 'version', 'ran_version', 'pieces', 'kept_at')->limit(1)->get();
    }

    public function keep(PolicyPiecesDTO $pieces, string $version): bool
    {
        $row = KeptPolicyPiecesModel::query()->find($pieces->module) ?? new KeptPolicyPiecesModel(['module' => $pieces->module]);
        $row->fill(['version' => $version, 'pieces' => StoredPieces::encode($pieces)]);

        if (! $row->isDirty(['version', 'pieces'])) {
            return false;
        }

        // What a module says now is what runs now
        return $row->fill(['ran_version' => $version, 'kept_at' => now()])->save();
    }

    public function noteThatRan(string $module, string $version): void
    {
        KeptPolicyPiecesModel::query()->whereKey($module)->update(['ran_version' => $version]);
    }

    public function forget(string $module): bool
    {
        return KeptPolicyPiecesModel::query()->whereKey($module)->delete() > 0;
    }
}
