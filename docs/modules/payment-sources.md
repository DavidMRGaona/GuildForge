# Payment sources

A module that receives payments (membership fees, paid registrations, bookings) can offer them to other modules, without either side importing the other. The treasury module enters each one in the association's book; any other consumer may read them the same way. For the rest of the module SDK, see the [module development guide](./README.md).

This says **what was paid**. What something costs is another contract: the [fee schedule](./fee-schedule.md).

`requires.core` is mandatory: set it to the core release with #1024 or later. On an older core the module breaks: the container cannot build anything that takes `PaymentPublisherInterface`, and nothing reads its sources.

## Contents

1. [Pieces](#pieces)
2. [Offering a source](#offering-a-source)
3. [Payments](#payments)
4. [History](#history)
5. [Describing payments](#describing-payments)
6. [Announcing changes](#announcing-changes)
7. [Reading sources](#reading-sources)
8. [Failing closed](#failing-closed)
9. [Testing](#testing)

## Pieces

| Piece | Where | What it does |
|---|---|---|
| `PaymentSourceInterface` | `App\Application\Payments\Contracts` | `type()`, `label()`, `payment($paymentId)`, `history($since, $cursor, $limit)`, `describe($paymentIds, $viewer)` |
| `PaymentDTO` | `App\Application\Payments\DTOs` | One payment: `id`, `amountCents`, `paidOn`, `method`, `concept`, `currency`; `invalidReason()` says what breaks the contract |
| `PaymentHistoryPageDTO` | same | `payments` and `nextCursor` (`null` on the last page) |
| `PaymentDescriptionDTO` | same | `paymentId`, `title`, optional `url`: how a payment is shown to somebody |
| `PaymentMethod` | `App\Domain\Payments` | `Cash`, `BankTransfer`, `Card`, `Other`: a closed list |
| `PaymentNotice` | same | `Recorded`, `Changed`, `Withdrawn` |
| `PaymentAnnounced` | `App\Domain\Payments\Events` | `sourceType`, `paymentId`, `notice`: ids only |
| `PaymentPublisherInterface` | `App\Application\Payments\Services` | `recorded()`, `changed()`, `withdrawn()` (`$type, $paymentId`): announce it once the change commits |
| `PaymentReaderInterface` | same | How consumers read sources: never throws, and every result says whether it was read |
| `PaymentSourceRegistryInterface` | same | The registered sources, as classes |

## Offering a source

Implement `PaymentSourceInterface` and return the class from the provider:

```php
public function registerPaymentSources(): array
{
    return [FeePaymentSource::class];
}
```

- `type()` is `<module>.<thing>` (`memberships.fee`): the module name, a dot and a name in snake_case or kebab-case, 100 characters at most. It must start with the module that registers it (`core.` for the core). Consumers store it with every payment, so it never changes.
- `label()` is translated («Cuotas de socios»).
- Sources are built from the container in each request or job that reads them, so they may take dependencies in their constructor. The registry keeps only the class, never an instance: keep no state across requests.

A class that is not a source, has an invalid type or one that does not start with its module is left out for good, with a warning (once a day per class and reason). Two classes with one type are **both** left out. A class that throws while it is built is left out only until it builds again.

## Payments

`payment($paymentId)` returns the payment as it is now, or `null` when the source does not hold it: the id is unknown, it is not paid, or it is nothing this contract calls a payment (0 €, another currency).

```php
public function payment(string $paymentId): ?PaymentDTO
{
    $fee = $this->fees->findPaid($paymentId);

    // Free, or in another currency: nothing this contract calls a payment
    if ($fee === null || $fee->amountCents <= 0 || $fee->currency !== PaymentDTO::CURRENCY) {
        return null;
    }

    return new PaymentDTO(
        id: $fee->id,
        amountCents: $fee->amountCents,
        paidOn: $this->timezone->toDisplay($fee->paidAt)->format('Y-m-d'),
        method: PaymentMethod::tryFrom($fee->method ?? '') ?? PaymentMethod::Other,
        concept: __('memberships::messages.payments.fee', ['year' => $fee->year]),
    );
}
```

- `id` is the record's own id (letters, digits, `.`, `_`, `:` and `-`, 191 characters at most, starting with a letter or a digit), never a title. A UUID is kept in lower case everywhere.
- `amountCents` is a whole number of euro cents, more than 0. Never work it out with floats: `(int) (19.99 * 100)` is 1998.
- `paidOn` is a **calendar day in the display zone**, `YYYY-MM-DD`, not an instant. A source that stores an instant converts it with `TimezoneServiceInterface::toDisplay()`. A future day is accepted: whether it is entered is the consumer's rule.
- `method` is one of the closed list; anything that fits none is `Other`.
- `concept` is what was paid («Cuota 2027»), in one line of plain text, cut to 200 characters. **Never who paid it, nor any personal data**: a consumer keeps it for years, and shows it to people who may not see the payer.
- `currency` is `EUR` and nothing else. A record in another currency is not offered (`null`), never read as euros.

**Leave out what is not a payment; do not build it.** A record of 0 € or in another currency given as a `PaymentDTO` reads as `Failed`, which changes nothing: a fee changed to 0 € would never be annulled, however many `withdrawn` you send. Answer `null`, and leave it out of `history()`.

Never throw for an unknown id. When the payment cannot be read, throw; never answer `null` for a failure.

**The same answer for everybody.** `payment()` and `history()` never read the signed-in user, the session or the request: they run in queued jobs and commands, where nobody is signed in.

`PaymentDTO` never throws when it is built. What breaks the contract is said by `invalidReason()` (`id`, `amount`, `currency`, `day`, `concept`) and refused by the reader, so one broken record does not take its history page with it. **An exception while you build one does**: the whole page is `Failed`, and the load stops there every time. Map stored values with `tryFrom()` and a default, never `from()`, which throws on an old, empty or unknown value.

An email in a concept is warned (`contact_in_concept`, without the text) and the payment is read all the same: the money was received. Fix the source.

## History

`history($since, $cursor, $limit)` returns every payment made on `$since` or later (a day, `YYYY-MM-DD`, included), for the first load and for periodic checks:

- In a stable order, `$limit` payments at most per page (the core never asks for more than `PaymentHistoryPageDTO::MAX_LIMIT`, 500), each once and as `payment()` would return it.
- `$cursor` is `null` for the first page; afterwards it is the previous page's `nextCursor`. It is yours and opaque to the caller (an encoded last id, say), never an offset that a new row would shift. `nextCursor` is `null` on the last page and only there, and never the cursor it was given. The caller passes the same `$since` for the whole walk.
- A cursor you cannot read throws; never start again from the first page.
- When payments are stored with an instant, the start of the first day is `TimezoneServiceInterface::displayDayRange($since)[0]`.

## Describing payments

`describe($paymentIds, $viewer)` says how to show the payments asked for to `$viewer` (`null` is a guest), keyed by payment id, decided with the module's own access rule:

- to whoever may see the payer: their name and, optionally, a link to the panel;
- to anybody else: a neutral title («Cuota de socio») and **no link**.

Which name: the account name (`users.name`), or the one in your own records, only to whoever may already read it in the panel. If your rule lets somebody else know who paid, give them the public name (`display_name`), and the neutral title when there is none. The account name never stands in for a missing public name outside the team.

Never an email, a phone or an address, whoever is viewing: the core drops a description whose title holds an email. Leave out only the ids you do not know. A link is a path of the site or an https address; the core drops any other link and keeps the title.

## Announcing changes

```php
public function __construct(private PaymentPublisherInterface $payments) {}

public function deleteFee(Fee $fee): void
{
    DB::transaction(function () use ($fee): void {
        $wasPaid = $fee->isPaid();
        $this->fees->delete($fee->id);

        if ($wasPaid) {
            $this->payments->withdrawn('memberships.fee', $fee->id);
        }
    });
}
```

| Call | When |
|---|---|
| `recorded($type, $id)` | A payment was received |
| `changed($type, $id)` | Its amount, day, method or concept changed |
| `withdrawn($type, $id)` | It was annulled: deleted by hand, marked as not paid again, or changed into something the contract does not accept (0 €, another currency) |

**`withdrawn` is the only sign of an annulment.** A payment a source stops returning without it is not annulled: whoever keeps it keeps it. So:

- send it in every path that annuls a payment, not only when the record is deleted;
- once it is annulled, `payment()` answers `null` for it;
- do **not** send it when the money was received but its record goes for another reason (the payer was deleted, their data was erased): the association did receive it.

Call the publisher inside the change's transaction or after it. `PaymentAnnounced` is dispatched once the transaction commits (at once outside one), never when it rolls back, and never while an impersonation lasts or inside its safety net. It never throws. Never dispatch `PaymentAnnounced` yourself.

### Several notices in one transaction

A payment announced several times in one transaction (savepoints included) is announced **once**, with the strongest notice, whatever their order: `withdrawn`, then `recorded`, then `changed`.

| In one transaction | Announced |
|---|---|
| `changed`, `changed` | `changed` |
| `recorded`, `changed` | `recorded` |
| `changed`, `withdrawn` (or the other way round) | `withdrawn` |
| `recorded`, `withdrawn` | `withdrawn` |
| `withdrawn`, `recorded` (annulled and recorded again) | `withdrawn`; the consumer finds the payment when it asks the source |
| `changed`, and `withdrawn` in a savepoint that rolled back | `changed` |

So a withdrawal is never lost behind another notice. In two transactions, each one announces its own.

### When it cannot be announced

Nothing that goes wrong here reaches the module:

| What happens | `recorded`, `changed` | `withdrawn` |
|---|---|---|
| The type or the id is invalid | Dropped, warned once a day | Dropped, logged as an error every time |
| A listener throws (a queue that cannot take the job) | Warned once a day | Logged as an error every time |
| Another commit callback of the same transaction throws before | Not announced, **no trace** | Not announced, **no trace** |
| The process is killed between the commit and the announcement | Not announced, **no trace** | Not announced, **no trace** |
| The consumer's module is disabled | Reaches nobody, no trace | Reaches nobody, no trace |

Laravel runs the commit callbacks of a transaction one after another and stops at the first that throws, so nothing in the core can promise that every notice goes out, nor that each one lost is logged. The core does not store them either.

So a consumer also goes over its sources periodically (every night, see [Reading sources](#reading-sources)). Walking the history brings back a `recorded` or a `changed`; nothing brings back a `withdrawn`, and a payment the source no longer returns is marked for somebody to review.

## Reading sources

A consumer listens to `PaymentAnnounced` (queued) and reads through `PaymentReaderInterface`, never by calling sources or the registry's classes.

**Ask the source on every notice, also on `withdrawn`.** Queued listeners may run out of order, and a payment annulled and recorded again keeps its id: annulling it without asking would drop a payment that exists.

**Write every notice down before asking.** While the source is `Missing` or `Failed` nothing can be done with it, and a job that ends, well or in `failed_jobs`, leaves nothing behind: keep the notice, and let the nightly pass finish what the listener could not.

```php
public function handle(PaymentAnnounced $event): void
{
    $this->pending->add($event->sourceType, $event->paymentId, $event->notice); // a row of its own per notice
    $this->settle($event->sourceType, $event->paymentId);
}

/** Also called by the nightly pass */
private function settle(string $type, string $id): void
{
    Cache::lock("treasury:payment:{$type}:{$id}", 60)->block(10, function () use ($type, $id): void {
        $noted = $this->pending->of($type, $id); // before asking the source
        $result = $this->payments->payment($type, $id);

        if (! $result->isRead()) {
            return; // nothing is known: what is noted waits for the nightly pass
        }

        match (true) {
            $result->payment !== null => $this->book->follow($type, $result->payment), // whatever the notices say
            $noted->holds(PaymentNotice::Withdrawn) => $this->book->annul($type, $id),
            default => $this->book->markSourceUnavailable($type, $id),
        };

        $this->pending->forget($noted); // only the rows read above
    });
}
```

- The lock covers asking and writing, so nobody writes what they read before somebody else annulled it. A notice that arrives meanwhile is a new row: it is not forgotten, and has its own turn. When the lock cannot be had, the notice is already written down.
- `annul()` and `markSourceUnavailable()` do nothing when the entry does not exist or is already annulled: a late `changed` may arrive after the annulment.
- **The nightly pass** calls `settle()` for every payment with something noted, for each one `history()` returns that is new or different from what is kept, and for each one kept that it does not return. It never writes the copy `history()` gave, which may be old by then.

| Method | Returns |
|---|---|
| `sources()` | `list<PaymentSourceSummaryDTO>` (`type`, `label`, `module`) of the sources offered now; one that fails is left out |
| `payment($type, $paymentId)` | `PaymentResultDTO`: `outcome`, `payment` (or `null`), `isRead()` |
| `history($type, $since, $cursor, $limit)` | `PaymentHistoryResultDTO`: `outcome`, `payments`, `nextCursor`, `rejectedIds`, `rejectedCount`, `isRead()`, `isLast()` |
| `describe($type, $paymentIds, $viewer)` | `PaymentDescriptionsResultDTO`: `outcome`, `descriptions` (a list), `find($id)`, `isRead()` |

`outcome` is a `PaymentReadOutcome`:

- `Read`: the answer. Read **without** a payment means the source does not hold it now, never that it was annulled.
- `Missing`: no module registers the type (it is disabled or gone).
- `Failed`: a source for it is registered but could not be read, or broke the contract.

`Missing` and `Failed` both mean «unknown»: **never change anything kept from a source because of them**.

- A history walk that meets a page it could not read stops there and tries again later; `isLast()` is only true for a page that was read. The reader only catches a page that points back to itself: a walk keeps the cursors it has seen (or a cap on pages) and stops when one comes back.
- **A page without payments is not the end**: it may be empty, or have had all of them rejected, and still have a `nextCursor`. Go on until `isLast()`.
- `rejectedIds` are payments that exist but broke the contract: never take them for payments that are gone. `rejectedCount` also counts those without a usable id. **Show them to whoever keeps the book**: it is money received that did not come in, and otherwise only the log says so.
- Being absent from a history is not being gone: the payment's day may have moved to before `$since`. Ask `payment()` for it.
- Never store the payer's name: ask `describe()` for the person viewing, each time.

## Failing closed

| What happens | Result |
|---|---|
| The class is not a source, has an invalid or foreign type | Left out of the registry for good (`Missing`), warned |
| The class throws while it is built | `Failed`, tried again on the next lookup. While its type cannot be read, every type nobody offers is `Failed`, since it may be that one's |
| Two classes with one type | Both left out (`Failed`), warned. Known limit: while one of them cannot be built its type is unknown, so the other is offered until it builds |
| `payment()`, `history()` or `describe()` throws | `Failed`, warned |
| `payment()` returns a payment that breaks the contract, or another one than asked | `Failed`, warned: never «no payment» |
| A payment of a history page breaks the contract, or is older than `$since` | Left out alone, warned and told in `rejectedIds` / `rejectedCount` |
| A payment twice in one history page | Both left out and told: which one is true cannot be known |
| A history page longer than asked, or whose `nextCursor` is the cursor given | `Failed` |
| `$since` is not a day | `Failed`, without asking the source |
| `describe()` returns payments not asked for | Dropped |
| A malformed description, or one with an email | Dropped and warned; nothing well formed at all is `Failed` |
| A link that is neither a site path nor https | Dropped, the title kept |
| A concept with an email | Read, and warned without its text |
| An id that cannot be a payment's | `payment()` is read without one, without asking the source |

Warnings are logged once a day per type and reason (a withdrawal that could not be announced, every time and as an error). They name the type, the module, the class and the reason, and an exception only by its class: a message may carry what a person can see. One source failing never affects another that is offered.

## Testing

Extend `Tests\Support\Payments\PaymentSourceTestCase`, set `$moduleName` and say how to build the source, a payment, the records that are not one, how a payment is annulled, its payer's data and somebody who may see it. The test case enables the module before each test, so its provider registers the source as on a site:

```php
final class FeePaymentSourceTest extends PaymentSourceTestCase
{
    protected ?string $moduleName = 'memberships';

    protected function paymentSource(): PaymentSourceInterface
    {
        return $this->app->make(FeePaymentSource::class);
    }

    protected function createPayment(): string
    {
        return $this->paidFeeOf($this->member)->id;
    }

    // Empty only when the module keeps nothing but payments
    protected function createRecordsThatAreNoPayment(): array
    {
        return [
            $this->unpaidFeeOf($this->member)->id,
            $this->paidFeeOf($this->member, amountCents: 0)->id,
            $this->paidFeeOf($this->member, currency: 'USD')->id,
        ];
    }

    // Through the module's own code, which has to announce it as withdrawn
    protected function annulPayment(string $paymentId): void
    {
        $this->app->make(MembershipFeeServiceInterface::class)->delete($paymentId);
    }

    protected function payerName(string $paymentId): string
    {
        return $this->member->name;
    }

    protected function payerContactDetails(string $paymentId): array
    {
        return [$this->member->email, $this->member->phone];
    }

    protected function viewerWhoSeesPayers(): Authenticatable
    {
        return $this->userWith('memberships:members.view_any');
    }
}
```

A test with another base class can use the trait `PaymentSourceContractTests` directly: it implements `paymentSourceOwner()` and boots the module first. Override `unknownPaymentId()` when the source's ids are not UUIDs.

It checks that the source is registered and read by the core, an unknown id is `null`, a payment keeps the contract and its concept names nobody, the records that are no payment are not offered, a payment annulled is announced as `withdrawn` and no longer offered, `payment()` and `history()` answer the same whoever is signed in, the history walks to the end, agrees with `payment()`, starts on the day asked for, throws on a cursor it cannot read and skips nothing when a payment already read is annulled (a cursor that is an offset does), and `describe()` gives the name only to who may see it and contact details to nobody.

Test the notices yourself, one test per path that records, changes or annuls a payment (deleted, marked as not paid, changed to 0 € or to another currency), with the trait `Tests\Support\Payments\FakesPaymentEvents`:

```php
$this->fakePaymentEvents();
$this->fees->delete($fee->id);
$this->assertPaymentAnnounced('memberships.fee', $fee->id, PaymentNotice::Withdrawn);
```

A consumer's test puts payments in `Tests\Support\Payments\InMemoryPaymentSource` and reads them through the real reader: `install($this->app)` in `setUp()`, `put($payment, $payer)` (also one that breaks the contract), `putUnpaid($id)`, `remove($id)`, `letSeePayers($viewer)`, and `breakDown()` / `repair()` for `Failed`. A type nobody registers is `Missing`.
