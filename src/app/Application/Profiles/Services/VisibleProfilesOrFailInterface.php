<?php

declare(strict_types=1);

namespace App\Application\Profiles\Services;

use App\Application\Profiles\DTOs\VisibleProfileDTO;
use App\Domain\Profiles\Exceptions\VisibleProfilesUnavailableException;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;

/**
 * VisibleProfilesInterface::among() for a list that must tell a failure apart (core#871): a leaderboard
 * that says «nobody is here yet» or «you are not listed because you have no public name» must not say
 * it when the profiles could not be read or decided. The same ids, order, DTO and rule
 * (ProfileAccessRule) as among(), except that it never leaves a profile out because something failed:
 *
 * - the read failed (the database, a row the profile page would not answer), or
 * - the access rule could not ask about the viewer something a profile among them needs (email
 *   verification for `members`, membership for `association`); a check none of them needs never fails it.
 *
 * Then it throws VisibleProfilesUnavailableException, with no cause and no detail. The list logs one
 * warning with the class of what failed only (ProfileAccessUnavailableException when it was the rule);
 * when the rule failed, the rule has logged its own warning first, with the account id and the class of
 * the check that threw, as it does for among(). An empty list therefore always means that nobody among
 * them is visible.
 * Asking about more than VisibleProfilesInterface::MAX_IDS accounts still throws InvalidArgumentException
 * before anything is read.
 *
 * An interface of its own rather than a method of VisibleProfilesInterface, which modules' test doubles
 * implement since core 3.92.0: a new method would break them. The core's VisibleProfiles implements
 * both, and so does the double Tests\Support\Profiles\FakeVisibleProfiles.
 */
interface VisibleProfilesOrFailInterface
{
    /**
     * @param  list<string>  $userIds  read in lower case, repeated ids and anything that is not an account id ignored
     * @param  Authenticatable|null  $viewer  the person viewing (the request's user), null for a guest
     * @return list<VisibleProfileDTO> every profile the viewer may see, in the order of the ids
     *
     * @throws InvalidArgumentException when more than VisibleProfilesInterface::MAX_IDS accounts are asked about
     * @throws VisibleProfilesUnavailableException when the profiles could not be read or who sees them could not be decided
     */
    public function amongOrFail(array $userIds, ?Authenticatable $viewer): array;
}
