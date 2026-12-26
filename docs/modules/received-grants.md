# Received grants

The grants an association receives are kept by a module (treasury), but other modules want to show them: the transparency portal tells members, and anybody when the board decides so, who gave the association public money and how much. A module never reads another module, so this contract lets the module that keeps the grants offer them, and lets any consumer read them without knowing which module that is. For the rest of the module SDK, see the [module development guide](./README.md).

| Contract | Hook | What it gives |
|----------|------|---------------|
| `ReceivedGrantsProviderInterface` | `registerReceivedGrantsProvider()` | Every grant awarded, from the one module that keeps them |
| `ReceivedGrantsInterface` (to use, not to implement) | — | The same grants, failing closed |

The contracts live in `App\Application\Association\Grants\Contracts` and `…\Services`, the DTOs in `App\Application\Association\Grants\DTOs` and the outcomes in `App\Application\Association\Grants\Enums\ReceivedGrantsOutcome`. `requires.core` is mandatory for a module that offers or reads them: set it to the core release with #1026 or later.

It is not the contract of [Payment sources](./payment-sources.md), which tells each payment that came in, whatever module took it.

## Nothing is public until somebody decides it

**A consumer never publishes a grant on its own.** Offering a grant only says that it was awarded, not that it may be shown:

- The provider does not tell public money from private money: a company's sponsorship may be kept as a grant.
- Its texts (`grantor`, `reference`, `purpose`) were written for whoever keeps the books and **may name people**. Somebody reads them before they are published, and what they approve is what stays published: a text that changes later in the books never replaces it on its own.

Amounts have nothing of this, so a consumer may keep those of a grant already published up to date.

Whoever chooses what to publish sees every grant awarded, even without permission to see the module that keeps them. That is accepted, and it is all they see.

## One provider at most

There is one book of grants, so one module at most may offer it: two would tell the same money twice. When two modules register a provider, **neither counts** and the grants are unavailable, so the answer never depends on the order modules load. The mechanism is the one of the [fee schedule](./fee-schedule.md#one-provider-at-most): the hook is read as soon as the module's provider is built, so a module that fails further on still counts as offering the grants, and a hook that throws leaves them offered but broken.

## Offering the grants

```php
public function registerReceivedGrantsProvider(): ?string
{
    return TreasuryReceivedGrantsProvider::class;
}
```

`receivedGrants()` returns **every grant somebody awarded, whatever its date**, as it is now. **One justified or closed goes on in the list for good**: consumers take one that is not there any more as withdrawn, and stop showing it. Only one still asked for or rejected is left out. An empty list means that there are none: never throw for that, and never return an empty list for a failure (let the exception go up).

`ReceivedGrantDTO` takes:

| Field | What it is |
|---|---|
| `id` | The record's own id, stable (letters, digits, `.`, `_`, `:` and `-`, 191 characters at most). A UUID is kept in lower case. Consumers store it, so it never changes |
| `grantor` | Who gives it. Required, cut to 150 characters |
| `reference` | The call it is of, or its file number. Required, cut to 120 |
| `purpose` | What it is given for, cut to 1000; blank is `null` |
| `awardedOn` | The calendar day it was awarded, `YYYY-MM-DD`, not an instant |
| `awardedCents` | What was awarded, in euro cents, above zero |
| `receivedCents` | What has come in until now, whatever was returned later |
| `returnedCents` | What has been given back until now |

- Texts are kept on one line, without control or format characters.
- Never work out cents with floats: `(int) (19.99 * 100)` is 1998.
- Amounts are not compared with one another: more may have come in than was awarded, and it is told as the books have it.
- Which year a grant belongs to is up to the consumer, from `awardedOn`.
- Never offer notes, a report, what it was spent on, suppliers or vouchers: there is no field for them on purpose.
- Answer the same for everybody: never read the signed-in user, the session or the request. The reader is asked from scheduled commands.
- Work the figures out in one query, not one per grant.
- The core builds the provider on every call: never bind it as a singleton holding state, and never inject `ReceivedGrantsInterface` into it.

The DTO throws `InvalidReceivedGrantException` when a rule is broken. **One broken grant makes the whole answer unavailable**: a list that silently misses one reads as complete. So a provider makes sure that nothing its module accepts breaks a rule here. Watch the texts: a grantor or a reference that holds only an invisible character (a zero-width space, a soft hyphen) is blank once cleaned, and `InvalidReceivedGrantException` is thrown.

## Reading the grants

Consumers inject `ReceivedGrantsInterface` and call `current()`. It never throws and returns a `ReceivedGrantsResultDTO`:

| `outcome` | What it means | What a consumer does |
|---|---|---|
| `Read` | The provider answered. `grants` are all there are, maybe none | Uses them |
| `NotOffered` | No running module keeps grants: it is not installed, or it is disabled or incompatible | Works on its own, and keeps what it had |
| `Unavailable` | A module keeps them, or may, and nobody can tell which there are | Keeps what it had, and says it could not be read |

**Only `Read` is an answer.** Any other outcome has no grants and must never be shown or taken as "no grants", nor withdraw one that was read before.

- `module` is the module that answers, only when `Read`. Ids are its own, so keep them with that name. A grant of another module that is not in the answer has not been withdrawn.
- `find($id)` gives one grant, or `null`. In a `Read` result of the module that gave the id, `null` says that it is not awarded any more, or that it was deleted.
- `isRead()` is a shortcut for the outcome.

```php
$result = $this->receivedGrants->current();

if (! $result->isRead() || $result->module !== $published->source_module) {
    return; // keep the last figures: this is not "there are none"
}

$grant = $result->find($published->source_grant_id);
```

A page visited by many should show the figures it keeps and refresh them from a scheduled command, so a provider that fails never leaves it empty.

`Unavailable` covers two providers, one that cannot be built, does not implement the contract, throws or breaks the contract (an invalid grant, something other than a list, an id repeated) and, when nobody offers the grants, a module that is enabled and compatible but not loaded, or modules that cannot be read. The core does not know which module keeps the grants, so **any broken module is enough**, also on a site where nobody keeps them: a consumer must not wait for `NotOffered` to let people go on by hand.

The reader is bound per request or job. Problems are logged once a day each, with the contract, the reason (`several_providers`, `unbuildable`, `not_a_provider`, `threw`, `broke_contract`, `repeated_id`, `module_not_loaded`, `modules_unreadable`), the provider class, its module, the exception class and, when one grant is at fault and it is known, its id (`grant`) and the rule it breaks (`rule`). Never an exception's message, a text or an amount. The first broken grant is the one named; once it is mended, the next one is told the same day. Rules (`ReceivedGrantRule`): `unstable_id` (told without the id, since it may be a title), `blank_grantor`, `blank_reference`, `invalid_day`, `nothing_awarded`, `negative_amount`. A value of the wrong type is told without the id. A site where nobody keeps grants logs nothing: that is not a fault.

## Testing

The support is in `Tests\Support\Association\Grants`:

- **The module that offers the grants** extends `ReceivedGrantsProviderTestCase` (a `ModuleTestCase` that enables the module) with `$moduleName`, and says how to build its provider and its grants (`receivedGrantsProvider()`, `createAwardedGrants()`, with one in every state it goes through once awarded, and `createGrantsNotAwarded()`). The checks, in `ReceivedGrantsProviderContractTests`, make sure the module registers the provider, the core reads it, no grants are read as an empty list, the ones justified and closed are still offered, what nobody awarded is left out and the answer is the same for a guest, a signed-in account, an association member and an administrator. What they cannot check: that the amounts are right, and that no state was forgotten in `createAwardedGrants()`.
- **Consumers** use the trait `FakesReceivedGrants` (in any `Tests\TestCase`): `fakeReceivedGrants($grants, $failure, $module)` makes a `FakeReceivedGrantsProvider` the only provider and returns it, so a test may change its `$grants` or its `$failure` afterwards. With a failure the outcome is `Unavailable`, and `withoutReceivedGrants()` leaves the site without a provider (`NotOffered`). Test the three outcomes.
