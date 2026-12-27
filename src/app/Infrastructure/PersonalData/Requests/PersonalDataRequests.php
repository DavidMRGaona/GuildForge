<?php

declare(strict_types=1);

namespace App\Infrastructure\PersonalData\Requests;

use App\Application\AccountDeletion\DTOs\ModulesLeftOutDTO;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Impersonation\Services\ImpersonationContextInterface;
use App\Application\Mail\Services\MailTestServiceInterface;
use App\Application\Modules\Services\InactiveModulesInterface;
use App\Application\PersonalData\DTOs\PersonalDataCopyDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasedDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasurePreviewDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasuresResultDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataFindingDTO;
use App\Application\PersonalData\DTOs\PersonalDataFindingsDTO;
use App\Application\PersonalData\DTOs\PersonalDataTargetDTO;
use App\Application\PersonalData\Enums\PersonalDataReadOutcome;
use App\Application\PersonalData\Services\PersonalDataArchiveBuilderInterface;
use App\Application\PersonalData\Services\PersonalDataBatchReaderInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\PersonalData\Services\PersonalDataRequestsInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Domain\PersonalData\Exceptions\PersonalDataArchiveException;
use App\Domain\PersonalData\Exceptions\PersonalDataErasureFailedException;
use App\Domain\PersonalData\Exceptions\PersonalDataRequestRefusedException;
use App\Domain\PersonalData\Requests\PersonalDataRequestRefusal;
use App\Domain\PersonalData\Requests\PersonalDataRequestRules;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\PersonalDataRequestModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\PersonalData\AccountErasureSubject;
use App\Infrastructure\PersonalData\Exports\DataExportFiles;
use App\Infrastructure\PersonalData\PersonalDataReader;
use App\Notifications\PersonalData\PersonalDataCopyMadeNotification;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * «Datos personales» (core#1059). An address is asked for as an account only when that account proved it
 * is its own; otherwise as an address alone, and accounts that merely name it are only pointed at. The
 * person is found again, under the locks, when something is erased. Logs carry ids and the address's
 * fingerprint only.
 */
final readonly class PersonalDataRequests implements PersonalDataRequestsInterface
{
    public function __construct(
        private ImpersonationContextInterface $impersonation,
        private AuthorizationServiceInterface $authorization,
        private Gate $gate,
        private PersonalDataReaderInterface $reader,
        private PersonalDataBatchReaderInterface $batches,
        private PersonalDataArchiveBuilderInterface $builder,
        private DataExportFiles $files,
        private InactiveModulesInterface $modules,
        private AccountAnonymizer $anonymizer,
        private PersonalDataRequestLog $log,
        private AddressMark $marks,
        private SiteBrandingServiceInterface $branding,
        private MailTestServiceInterface $mail,
    ) {}

    public function targetOfAddress(string $actorId, #[\SensitiveParameter] string $email): PersonalDataTargetDTO
    {
        $this->actor($actorId);

        return $this->locateAddress($email);
    }

    public function targetOfAccount(string $actorId, string $userId): PersonalDataTargetDTO
    {
        $this->actor($actorId);

        return $this->locateAccount($userId);
    }

    public function find(string $actorId, PersonalDataTargetDTO $target): PersonalDataFindingsDTO
    {
        $this->actor($actorId);
        $findings = $this->findings($target->subject);
        $email = $target->subject->email();
        Log::info('Personal data looked up by the administration', [
            'actor_id' => $actorId,
            'user_id' => $target->subject->userId(),
            'address_mark' => $email === null ? null : $this->marks->of($email),
        ]);

        return $findings;
    }

    private function findings(PersonalDataSubject $subject): PersonalDataFindingsDTO
    {
        $descriptions = $this->reader->describe();

        if (! $descriptions->isRead()) {
            throw $this->unavailable($descriptions->failedSources);
        }

        $findings = [];
        $failed = [];

        // One batch at a time and let go, as the ZIP is written: only how much there is matters here
        foreach ($descriptions->sources as $source) {
            $records = null;
            $notice = null;
            $forStaff = null;
            $outcome = $this->batches->readInBatches($source->key, $subject, static function (PersonalDataExportDTO $batch) use (&$records, &$notice, &$forStaff): void {
                $records = ($records ?? 0) + count($batch->records);

                if ($batch->needsReview) {
                    $notice = $batch->data['notice'] ?? null;
                    $forStaff = $batch->forStaff;
                }
            });

            if ($outcome !== PersonalDataReadOutcome::Read) {
                $failed[] = $source->key;

                continue;
            }

            $findings[] = new PersonalDataFindingDTO(
                $source->key,
                $source->label,
                $source->module,
                // Something with no record of its own still counts
                $records === null ? 0 : max(1, $records),
                is_string($notice) ? $notice : null,
                $forStaff,
            );
        }

        if ($failed !== []) {
            throw $this->unavailable($failed);
        }

        return new PersonalDataFindingsDTO($findings, $this->leftOut($descriptions->inactiveModules, $descriptions->undeclaredModules));
    }

    public function previewErasure(string $actorId, PersonalDataTargetDTO $target): PersonalDataErasurePreviewDTO
    {
        $actor = $this->actor($actorId);

        if ($target->isAccount()) {
            // Told before anything is shown; asked again with the account held
            $this->assertMayErase($actor, $this->account((string) $target->subject->userId()));
        }

        // Counted again: the page may have been open for a while since the person was looked up
        $found = $this->findings($target->subject)->sources;

        return $this->described($this->reader->previewErasure($target->subject), $found);
    }

    public function export(string $actorId, PersonalDataTargetDTO $target, bool $tellPerson): PersonalDataCopyDTO
    {
        $this->actor($actorId);

        if ($target->addressUnreadable) {
            throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::AddressUnreadable);
        }

        $this->assertStillThere($target);
        $name = $this->files->newName();

        try {
            [$stream, $bytes, $toReview, $modules, $filesLeftOut] = $this->prepare($name, $target->subject);
        } finally {
            // Gone from the disk while it is still open: nothing is left to forget, even if the download is cut
            if (! $this->files->delete($name)) {
                Log::warning('A copy of personal data made for the administration could not be deleted at once; the hourly cleaning will.');
            }
        }

        // Before it is handed over: a copy nobody wrote down never leaves
        DB::transaction(fn (): PersonalDataRequestModel => $this->log->exported($actorId, $target->subject, $toReview, $modules, $filesLeftOut));

        return new PersonalDataCopyDTO($stream, $bytes, $toReview, $modules, $tellPerson ? $this->tell($target->subject) : null, $filesLeftOut);
    }

    public function erase(string $actorId, PersonalDataTargetDTO $target, string $acceptance, ?string $transferArticlesTo = null): PersonalDataErasedDTO
    {
        $actor = $this->actor($actorId);
        $accept = static function (PersonalDataErasurePreviewDTO $kept) use ($acceptance): void {
            if (! hash_equals($kept->acceptance(), $acceptance)) {
                throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::KeptChanged);
            }
        };

        try {
            return $target->isAccount()
                ? $this->eraseAccount($actor, $target, $accept, $transferArticlesTo)
                : $this->eraseAddress($actorId, $target, $accept);
        } catch (PersonalDataErasureFailedException $failed) {
            throw $this->unavailable($failed->failedSources);
        }
    }

    /**
     * @param  \Closure(PersonalDataErasurePreviewDTO): void  $accept
     */
    private function eraseAccount(UserModel $actor, PersonalDataTargetDTO $target, \Closure $accept, ?string $transferArticlesTo): PersonalDataErasedDTO
    {
        $found = [];
        /** @var PersonalDataErasurePreviewDTO|null $done */
        $done = null;
        $result = $this->anonymizer->anonymize(
            (string) $actor->id,
            (string) $target->subject->userId(),
            $transferArticlesTo,
            function (UserModel $user) use ($actor, $target, &$found): void {
                $this->assertMayErase($actor, $user);
                $this->assertStillThere($target);
                // With the account held and before anything changes: what was shown must still be what there is
                $found = $this->findings($target->subject)->sources;
            },
            static function (PersonalDataErasurePreviewDTO $kept) use ($accept, &$found, &$done): void {
                $done = new PersonalDataErasurePreviewDTO($kept->kept, $kept->modules, $found);
                $accept($done);
            },
        );

        return $done instanceof PersonalDataErasurePreviewDTO
            // The account itself went, whatever else there was
            ? new PersonalDataErasedDTO($done->kept, $done->modules, true, true, $target->subject->email() === null, count($target->otherAccounts), $result->followUpFailed)
            : throw $this->unavailable([]);
    }

    /**
     * @param  \Closure(PersonalDataErasurePreviewDTO): void  $accept
     */
    private function eraseAddress(string $actorId, PersonalDataTargetDTO $target, \Closure $accept): PersonalDataErasedDTO
    {
        /** @var PersonalDataErasurePreviewDTO|null $done */
        $done = null;
        /** @var PersonalDataRequestModel|null $entry */
        $entry = null;
        $followUpFailed = false;

        try {
            DB::transaction(function () use ($actorId, $target, $accept, &$done, &$entry): void {
                $this->assertStillThere($target);
                $found = $this->findings($target->subject)->sources;
                $done = $this->described($this->reader->eraseFor($target->subject), $found);
                $accept($done);
                $entry = $this->log->erased($actorId, $target->subject, $done->kept, $done->modules);
            });
        } catch (Throwable $exception) {
            // As when an account goes: what follows the commit may fail, and the data is gone all the same
            if (! $entry instanceof PersonalDataRequestModel || ! PersonalDataRequestModel::query()->whereKey($entry->id)->exists()) {
                throw $exception;
            }

            Log::error('The personal data of an address was erased, but something that follows it failed.', [
                'request_id' => $entry->id,
                'exception' => $exception::class,
            ]);
            $followUpFailed = true;
        }

        return $done instanceof PersonalDataErasurePreviewDTO
            ? new PersonalDataErasedDTO($done->kept, $done->modules, $done->goes() !== [], otherAccounts: count($target->otherAccounts), followUpFailed: $followUpFailed)
            : throw $this->unavailable([]);
    }

    /**
     * @return array{0: resource, 1: int, 2: list<string>, 3: ModulesLeftOutDTO, 4: int}
     */
    private function prepare(string $name, PersonalDataSubject $subject): array
    {
        try {
            $path = $this->files->pathForNew($name);
            $archive = $this->builder->build($subject, $path, PersonalDataRequestRules::MAX_COPY_BYTES);

            // What everything else takes is only known now: again, with the files that fit next to it
            if ($archive->bytes > PersonalDataRequestRules::MAX_COPY_BYTES && $archive->attachmentBytes > 0) {
                $rest = $archive->bytes - $archive->attachmentBytes + PersonalDataRequestRules::COPY_MARGIN_BYTES;
                $archive = $this->builder->build($subject, $path, max(0, PersonalDataRequestRules::MAX_COPY_BYTES - $rest));
            }
        } catch (PersonalDataArchiveException $exception) {
            // Its message names a step or a class and a place, never the person
            Log::error('A copy of personal data could not be prepared for the administration.', ['problem' => $exception->getMessage()]);

            throw $exception->failedSources === []
                ? PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::CopyNotPrepared)
                : $this->unavailable($exception->failedSources);
        }

        if (! $archive->written) {
            throw $this->unavailable($archive->failedSources);
        }

        if ($archive->bytes > PersonalDataRequestRules::MAX_COPY_BYTES) {
            throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::CopyTooLarge);
        }

        $modules = $this->leftOut($archive->inactiveModules, $archive->undeclaredModules);
        $stream = $this->files->open($name);

        return $stream === null
            ? throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::CopyNotPrepared)
            : [$stream, $archive->bytes, $archive->sourcesToReview, $modules, $archive->attachmentsLeftOut];
    }

    /**
     * To the address itself, account or not. One nobody proved is never written to: the subject has none then.
     */
    private function tell(PersonalDataSubject $subject): bool
    {
        $email = $subject->email();

        if ($email === null) {
            return false;
        }

        try {
            $notification = new PersonalDataCopyMadeNotification($this->branding->siteName(), now()->toIso8601String());

            // Queued, but what the mail settings stop is dropped later without an error
            if ($this->mail->whyMailWouldNotLeave() !== null) {
                Log::warning('The mail settings stop the mail that tells somebody of a copy of their data.', ['user_id' => $subject->userId()]);

                return false;
            }

            Notification::route('mail', $email)->notify($notification);
        } catch (Throwable $exception) {
            Log::error('Somebody could not be told that the administration made a copy of their data.', [
                'user_id' => $subject->userId(),
                'exception' => $exception::class,
            ]);

            return false;
        }

        return true;
    }

    /**
     * @param  list<PersonalDataFindingDTO>  $found
     */
    private function described(PersonalDataErasuresResultDTO $result, array $found): PersonalDataErasurePreviewDTO
    {
        if (! $result->isRead()) {
            throw $this->unavailable($result->failedSources);
        }

        return new PersonalDataErasurePreviewDTO($result->retainedByLaw(), $this->leftOut($result->inactiveModules, $result->undeclaredModules), $found);
    }

    /**
     * @param  list<string>  $inactive
     * @param  list<string>  $undeclared
     */
    private function leftOut(array $inactive, array $undeclared): ModulesLeftOutDTO
    {
        try {
            return ModulesLeftOutDTO::tellingApart($inactive, $undeclared, $this->modules->read()->uninstalled);
        } catch (Throwable) {
            throw $this->unavailable([PersonalDataReader::MODULES]);
        }
    }

    /**
     * Who asks, allowed to and as themselves.
     */
    private function actor(string $actorId): UserModel
    {
        if ($this->impersonation->isActive()) {
            throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::Impersonating);
        }

        $actor = Str::isUuid($actorId) ? UserModel::query()->find($actorId) : null;

        return $actor instanceof UserModel && $this->authorization->can($actor, self::PERMISSION)
            ? $actor
            : throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::NotAllowed);
    }

    /**
     * The same rule as the user pages: whoever may delete the account, never one's own.
     */
    private function assertMayErase(UserModel $actor, UserModel $user): void
    {
        if ((string) $actor->id === (string) $user->id) {
            throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::OwnAccount);
        }

        if (! $this->gate->forUser($actor)->allows('delete', $user)) {
            throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::NotAllowed);
        }
    }

    private function assertStillThere(PersonalDataTargetDTO $target): void
    {
        $now = $target->searchedAddress === null
            ? $this->locateAccount((string) $target->subject->userId())
            : $this->locateAddress($target->searchedAddress);

        if (! $now->isSameAs($target)) {
            throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::PersonChanged);
        }
    }

    private function locateAddress(#[\SensitiveParameter] string $email): PersonalDataTargetDTO
    {
        try {
            $subject = PersonalDataSubject::forEmail($email);
        } catch (InvalidArgumentException) {
            throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::InvalidAddress);
        }

        $address = (string) $subject->email();
        $accounts = $this->accountsNaming($address);
        $owners = $accounts->filter(static fn (UserModel $user): bool => $user->email_verified_at !== null && $subject->matchesEmail($user->email));
        $others = array_values($accounts->diff($owners)->map(static fn (UserModel $user): string => (string) $user->id)->all());

        if ($owners->count() > 1) {
            throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::AmbiguousAddress);
        }

        $owner = $owners->first();

        return new PersonalDataTargetDTO(
            $owner instanceof UserModel ? PersonalDataSubject::forAccount((string) $owner->id, $address) : $subject,
            $address,
            $others,
        );
    }

    private function locateAccount(string $userId): PersonalDataTargetDTO
    {
        $user = $this->account($userId);
        $subject = AccountErasureSubject::of($user);
        $address = $subject->email();

        $others = [];

        if ($address !== null) {
            $accounts = $this->accountsNaming($address);
            $owners = $accounts->filter(static fn (UserModel $other): bool => $other->email_verified_at !== null && $subject->matchesEmail($other->email));

            // Somebody else proved the same address, written with other capitals: whose the guest data is, nobody knows
            if ($owners->count() > 1) {
                throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::AmbiguousAddress);
            }

            $others = array_values($accounts->diff($owners)->map(static fn (UserModel $other): string => (string) $other->id)->all());
        }

        return new PersonalDataTargetDTO($subject, null, $others, AccountErasureSubject::hasVerifiedAddress($user) && $address === null);
    }

    private function account(string $userId): UserModel
    {
        $user = Str::isUuid($userId) ? UserModel::query()->withTrashed()->whereNull('anonymized_at')->find($userId) : null;

        return $user instanceof UserModel ? $user : throw PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::UnknownAccount);
    }

    /**
     * Accounts with the address, proved or not, or waiting for it to be proved. Deactivated ones too. The
     * message of a query that fails holds the address, so it never goes any further.
     *
     * @return Collection<int, UserModel>
     */
    private function accountsNaming(#[\SensitiveParameter] string $address): Collection
    {
        try {
            return UserModel::query()
                ->withTrashed()
                ->whereNull('anonymized_at')
                ->where(static fn ($query) => $query
                    ->whereRaw('LOWER(TRIM(email)) = ?', [$address])
                    ->orWhereRaw('LOWER(TRIM(pending_email)) = ?', [$address]))
                ->orderBy('created_at')
                ->get();
        } catch (Throwable $exception) {
            Log::error('The accounts with an address could not be read; nothing was done.', ['exception' => $exception::class]);

            throw $this->unavailable([]);
        }
    }

    /**
     * @param  list<string>  $failedSources
     */
    private function unavailable(array $failedSources): PersonalDataRequestRefusedException
    {
        return PersonalDataRequestRefusedException::because(PersonalDataRequestRefusal::PersonalDataUnavailable, $failedSources);
    }
}
