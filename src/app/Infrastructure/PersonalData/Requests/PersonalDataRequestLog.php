<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Requests;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\PersonalData\DTOs\PersonalDataSourceErasureDTO;
use App\Domain\PersonalData\Requests\PersonalDataRequestAction;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataRequestModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The only writer of `personal_data_requests` (core#1059). It writes in the caller's transaction, so an
 * erasure is never kept without its entry nor the other way round; the technical log follows the commit,
 * with ids and the fingerprint only.
 */
final readonly class PersonalDataRequestLog
{
    public function __construct(
        private AddressMark $marks,
    ) {}

    /**
     * @param  list<string>  $sourcesToReview  keys of the sources that could not tell whose something is
     */
    public function exported(string $actorId, PersonalDataSubject $subject, array $sourcesToReview, ModulesLeftOutDTO $modules): PersonalDataRequestModel
    {
        return $this->write(
            PersonalDataRequestAction::Exported,
            $actorId,
            $subject,
            array_map(static fn (string $key): array => ['source' => $key, 'until' => null, 'review' => true], $sourcesToReview),
            $modules,
        );
    }

    /**
     * @param  list<PersonalDataSourceErasureDTO>  $kept  what the sources keep, and why
     */
    public function erased(string $actorId, PersonalDataSubject $subject, array $kept, ModulesLeftOutDTO $modules): PersonalDataRequestModel
    {
        return $this->write(
            PersonalDataRequestAction::Erased,
            $actorId,
            $subject,
            array_map(static fn (PersonalDataSourceErasureDTO $source): array => [
                'source' => $source->key,
                'until' => $source->erasure->retainedUntil?->format('Y-m-d'),
                'review' => $source->erasure->needsReview,
            ], $kept),
            $modules,
        );
    }

    /**
     * What was done with a person's data: with their account, or with their address.
     *
     * @return Builder<PersonalDataRequestModel>
     */
    public function about(PersonalDataSubject $subject): Builder
    {
        $userId = $subject->userId();
        $email = $subject->email();

        return PersonalDataRequestModel::query()->where(fn (Builder $query): Builder => $query
            ->when($userId !== null, static fn (Builder $query): Builder => $query->where('user_id', $userId))
            ->when($email !== null, fn (Builder $query): Builder => $query->orWhereIn('address_mark', $this->marks->everyOf((string) $email))));
    }

    /**
     * @param  list<array{source: string, until: string|null, review: bool}>  $kept
     */
    private function write(PersonalDataRequestAction $action, string $actorId, PersonalDataSubject $subject, array $kept, ModulesLeftOutDTO $modules): PersonalDataRequestModel
    {
        $email = $subject->email();
        $entry = PersonalDataRequestModel::query()->create([
            'action' => $action,
            'actor_id' => $actorId,
            'user_id' => $subject->userId(),
            'address_mark' => $email === null ? null : $this->marks->of($email),
            'kept' => $kept,
            'modules_left_out' => ['inactive' => $modules->inactive, 'uninstalled' => $modules->uninstalled, 'undeclared' => $modules->undeclared],
        ]);

        DB::afterCommit(static fn () => Log::info('Personal data '.$action->value.' by the administration', [
            'actor_id' => $entry->actor_id,
            'user_id' => $entry->user_id,
            'address_mark' => $entry->address_mark,
            'request_id' => $entry->id,
        ]));

        return $entry;
    }
}
