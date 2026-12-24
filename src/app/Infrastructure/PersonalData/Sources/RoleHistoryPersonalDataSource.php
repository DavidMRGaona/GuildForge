<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Sources;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\Authorization\Enums\RoleAuditEvent;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Infrastructure\Persistence\Eloquent\Models\RoleAuditEntryModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Carbon;

/**
 * Which roles the person was given or lost, and when (core#1266), never who did it. Whoever manages roles
 * also gets the changes they made, never on whose account. The record is the association's log of who
 * could do what: it stays until its period ends, naming an id that leads to nobody once the account is
 * anonymized. Erasing answers Anonymized.
 */
final class RoleHistoryPersonalDataSource extends AccountScopedPersonalDataSource
{
    private const string TEXTS = 'personal_data.sources.role_history.';

    public function __construct(private readonly PersonalDataValues $values) {}

    public function key(): string
    {
        return 'core.role-history';
    }

    public function label(): string
    {
        return __(self::TEXTS.'label');
    }

    public function describe(): array
    {
        return array_map(
            static fn (string $category): PersonalDataCategoryDTO => new PersonalDataCategoryDTO(
                __(self::TEXTS.'categories.'.$category),
                __(self::TEXTS.'categories.'.$category.'_purpose'),
                PersonalDataLegalBasis::LegitimateInterests,
            ),
            ['roles', 'performed'],
        );
    }

    protected function exportForAccount(string $userId): PersonalDataExportDTO
    {
        $data = ['roles' => [], 'performed' => []];
        $records = [];
        $explained = [];

        foreach (RoleAuditEntryModel::query()->with('role')->where('user_id', $userId)->orderBy('created_at')->orderBy('id')->get() as $entry) {
            $data['roles'][] = $this->data($entry->role_name, $entry->event, $entry->created_at);
            $records[] = $this->record('record', $this->roleName($entry), $entry->event, $entry->created_at);
            $explained[(string) $entry->role_id] = $entry->event === RoleAuditEvent::Assigned->value;
        }

        // A role held with no entry that says so: given before the history started, or by hand
        foreach ($this->rolesHeld($userId) as $role) {
            if (! ($explained[(string) $role->id] ?? false)) {
                $since = $role->getRelationValue('pivot')?->getAttribute('created_at');
                $since = $since instanceof Carbon ? $since : null;
                $data['roles'][] = $this->data($role->name, 'held', $since);
                $records[] = $this->record('record', $role->display_name ?: $role->name, 'held', $since);
            }
        }

        foreach (RoleAuditEntryModel::query()->with('role')->where('actor_id', $userId)->orderBy('created_at')->orderBy('id')->get() as $entry) {
            $data['performed'][] = $this->data($entry->role_name, $entry->event, $entry->created_at);
            $records[] = $this->record('performed_record', $this->roleName($entry), 'performed_'.$entry->event, $entry->created_at);
        }

        return $records === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO($data, $records);
    }

    /** The log stays as it is: it names an id alone, and the figures of past members are worked out from it */
    protected function eraseForAccount(string $userId): PersonalDataErasureDTO
    {
        return PersonalDataErasureDTO::anonymized();
    }

    /**
     * @return iterable<RoleModel>
     */
    private function rolesHeld(string $userId): iterable
    {
        return UserModel::query()->withTrashed()->find($userId)
            ?->roles()->orderBy('roles.name')->get() ?? [];
    }

    private function roleName(RoleAuditEntryModel $entry): string
    {
        return $entry->role?->display_name ?: $entry->role_name;
    }

    /**
     * @return array{role: string, event: string, at: string|null}
     */
    private function data(string $role, string $event, ?Carbon $at): array
    {
        return ['role' => $role, 'event' => $event, 'at' => $this->values->iso($at)];
    }

    private function record(string $title, string $role, string $event, ?Carbon $at): PersonalDataRecordDTO
    {
        return new PersonalDataRecordDTO(__(self::TEXTS.$title), [
            (string) __(self::TEXTS.'fields.role') => $role,
            (string) __(self::TEXTS.'fields.event') => (string) __(self::TEXTS.'events.'.$event),
            (string) __(self::TEXTS.'fields.when') => $this->values->when($at),
        ]);
    }
}
