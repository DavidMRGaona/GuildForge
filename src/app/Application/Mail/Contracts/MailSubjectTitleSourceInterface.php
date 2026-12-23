<?php

declare(strict_types=1);

namespace App\Application\Mail\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Optional: says what the things a module tells people about are called now (core#1229), for the list
 * of what each person muted. The core stores no title of a type with a source, since a stored one may
 * name somebody whose data was erased since. Modules return their implementations from
 * ModuleServiceProvider::registerMailSubjectTitleSources(), one per type.
 */
interface MailSubjectTitleSourceInterface
{
    /**
     * The type of the module's MailSubjectDTO: `<module>.<kind>` (`game-tables.table`), always the
     * same and starting with the module that registers it.
     */
    public function type(): string;

    /**
     * The titles the account may read now, by the rule of the page each thing belongs to. Leave out
     * anything else: what it may not read, what no longer exists and ids that could never be one
     * (PostgreSQL refuses to compare a uuid with other text).
     *
     * It decides for `$account`, never for who is signed in: the copy of somebody's data is made in a
     * queued job. Read them all in one go: the list of muted things has no limit.
     *
     * A failure is an exception: the things of this type then show no title.
     *
     * @param  list<string>  $ids
     * @return array<array-key, string> by the id asked for
     */
    public function titles(array $ids, Authenticatable $account): array;
}
