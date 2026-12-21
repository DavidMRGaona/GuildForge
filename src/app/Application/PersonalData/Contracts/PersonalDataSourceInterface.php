<?php

declare(strict_types=1);

namespace App\Application\PersonalData\Contracts;

use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;

/**
 * Says what personal data the core or a module keeps, hands it over and erases it (core#1055), so a
 * person can download their data, leave, and be forgotten by every module, also when they never had
 * an account (a guest's email). One source exports and erases the same data: nothing is ever handed
 * over that is not also erased.
 *
 * Modules return their implementations from ModuleServiceProvider::registerPersonalDataSources().
 * Sources are built from the container in each request or job that reads them; consumers read them
 * through PersonalDataReaderInterface, never directly.
 *
 * exportFor() and eraseFor() answer the same for everybody: they never read the signed-in user, the
 * session or the request (they run in queued jobs and commands). An account subject is matched by its
 * id and, when it carries one, by its verified email; an email subject by the stored address alone,
 * compared with PersonalDataSubject::matchesEmail() or normaliseEmail() (no case, no surrounding
 * spaces). Never put the subject's email in a log or an exception message.
 */
interface PersonalDataSourceInterface
{
    /**
     * `<module>.<thing>` (`game-tables.participants`), starting with the module that registers it
     * (`core.` for the core). Exports name their files after it, so it never changes.
     */
    public function key(): string;

    /** Translated label of what it keeps («Participantes de mesas») */
    public function label(): string;

    /**
     * Every kind of personal data it keeps, what for and on what legal basis; the same for
     * everybody, never empty.
     *
     * @return list<PersonalDataCategoryDTO>
     */
    public function describe(): array;

    /**
     * Everything it keeps of the subject, the readable version and the JSON one;
     * PersonalDataExportDTO::nothing() when it keeps nothing. Never throw for an unknown subject.
     * Never hand over secrets (passwords, keys, tokens) or other people's data.
     */
    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO;

    /**
     * Erases or anonymizes everything exportFor() hands over, so that nothing it keeps names the
     * person any more: erased() also when it kept nothing; retainedByLaw() only for what a law makes
     * it keep, until when and why (anything else is gone). It runs in the caller's transaction and
     * writes only to the database: anything outside it (a mailing provider, a file store) waits for
     * the commit (DB::afterCommit(), a queued job with afterCommit). Calling it twice is harmless.
     */
    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO;
}
