<?php

declare(strict_types=1);

namespace App\Application\SiteNotifications\Contracts;

/**
 * Optional: says which records of a module still are somebody (core#1216), for the notices that name
 * them (`namedPeople`). A notice stored while the person is being erased is not there yet when the
 * module forgets them, and would keep their name. With a source, the core asks right after storing it
 * and forgets it when the record is nobody's any more. Modules return their implementations from
 * ModuleServiceProvider::registerNamedPeopleSources(), one per type of PersonReference. A type without
 * a source works as before.
 *
 * It only helps if the module writes on the record, or locks it, before it calls
 * NoticesNamingPeopleInterface::forget(), in the same transaction: that is what the core waits for.
 */
interface NamedPeopleSourceInterface
{
    /**
     * The type of the references, as the notices give it: `<module>.<thing>`, always the same and
     * starting with the module that registers it.
     */
    public function type(): string;

    /**
     * The database table of the records, whose key is `id`. The core locks their rows in shared mode,
     * and nothing else, so it waits for an erasure under way: a source takes no lock of its own.
     */
    public function table(): string;

    /**
     * Those that exist and nobody has erased or anonymized. The rest are nobody, and every notice that
     * names them goes. Asked with their rows held, in a new query that sees what an erasure left: read
     * the records again, never something kept from before, and never the signed-in user.
     *
     * A failure is an exception: then nothing is forgotten, and it is asked again later.
     *
     * @param  list<string>  $ids  UUIDs in lower case
     * @return list<string> some of the ids asked for
     */
    public function stillSomebody(array $ids): array;
}
