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

    return $fee === null ? null : new PaymentDTO(
        id: $fee->id,
        amountCents: $fee->amountCents,
        paidOn: $this->timezone->toDisplay($fee->paidAt)->format('Y-m-d'),
        method: PaymentMethod::from($fee->method),
        concept: __('memberships::messages.payments.fee', ['year' => $fee->year]),
        currency: $fee->currency,
    );
}
```

- `id` is the record's own id (letters, digits, `.`, `_`, `:` and `-`, 191 characters at most, starting with a letter or a digit), never a title. A UUID is kept in lower case everywhere.
- `amountCents` is a whole number of euro cents, more than 0. Never work it out with floats: `(int) (19.99 * 100)` is 1998.
- `paidOn` is a **calendar day in the display zone**, `YYYY-MM-DD`, not an instant. A source that stores an instant converts it with `TimezoneServiceInterface::toDisplay()`. A future day is accepted: whether it is entered is the consumer's rule.
- `method` is one of the closed list; anything that fits none is `Other`.
- `concept` is what was paid («Cuota 2027»), in one line of plain text, cut to 200 characters. **Never who paid it, nor any personal data**: a consumer keeps it for years, and shows it to people who may not see the payer.
- `currency` must be `EUR`. Pass the record's own, so a payment in another currency is refused instead of read as euros.

Never throw for an unknown id. When the payment cannot be read, throw; never answer `null` for a failure.

**The same answer for everybody.** `payment()` and `history()` never read the signed-in user, the session or the request: they run in queued jobs and commands, where nobody is signed in.

`PaymentDTO` never throws when it is built. What breaks the contract is said by `invalidReason()` (`id`, `amount`, `currency`, `day`, `concept`) and refused by the reader, so one broken record does not take its history page with it.

## History

`history($since, $cursor, $limit)` returns every payment made on `$since` or later (a day, `YYYY-MM-DD`, included), for the first load and for periodic checks:

- In a stable order, `$limit` payments at most per page (the core never asks for more than `PaymentHistoryPageDTO::MAX_LIMIT`, 500), each once and as `payment()` would return it.
- `$cursor` is `null` for the first page; afterwards it is the previous page's `nextCursor`. It is yours and opaque to the caller (an encoded last id, say), never an offset that a new row would shift. `nextCursor` is `null` on the last page, and never the cursor it was given. The caller passes the same `$since` for the whole walk.
- A cursor you cannot read throws; never start again from the first page.
- When payments are stored with an instant, the start of the first day is `TimezoneServiceInterface::displayDayRange($since)[0]`.

## Describing payments

`describe($paymentIds, $viewer)` says how to show the payments asked for to `$viewer` (`null` is a guest), keyed by payment id, decided with the module's own access rule:

- to whoever may see the payer: their name and, optionally, a link to the panel;
- to anybody else: a neutral title («Cuota de socio») and **no link**.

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
- do **not** send it when the money was received but its record goes for another reason (the payer was deleted, their data was erased): the association did receive it.

Call the publisher inside the change's transaction or after it. `PaymentAnnounced` is dispatched once the transaction commits (at once outside one), never when it rolls back, and never while an impersonation lasts or inside its safety net. It never throws: an invalid type or id is dropped with a warning. Never dispatch `PaymentAnnounced` yourself.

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

A listener's failure (a queue that cannot take the job) never reaches the module. For `recorded` and `changed` it is warned once a day per type: reading the history picks them up. Nothing brings a `withdrawn` back, so each one lost is logged as an error with its type and id. The core does not store notices: one sent while the consumer's module is disabled reaches nobody, and the consumer finds out later that the source no longer returns the payment.

## Reading sources

A consumer listens to `PaymentAnnounced` (queued) and reads through `PaymentReaderInterface`, never by calling sources or the registry's classes.

**Ask the source on every notice, also on `withdrawn`.** Queued listeners may run out of order, and a payment annulled and recorded again keeps its id: annulling it without asking would drop a payment that exists.

```php
public function handle(PaymentAnnounced $event): void
{
    $result = $this->payments->payment($event->sourceType, $event->paymentId);

    if (! $result->isRead()) {
        // Missing or failed: nothing is known. Change nothing, and try again later
        $this->release(300);

        return;
    }

    if ($result->payment !== null) {
        $this->book->follow($event->sourceType, $result->payment); // whatever the notice was
    } elseif ($event->notice === PaymentNotice::Withdrawn) {
        $this->book->annul($event->sourceType, $event->paymentId);
    } else {
        $this->book->markSourceUnavailable($event->sourceType, $event->paymentId);
    }
}
```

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
- `rejectedIds` are payments that exist but broke the contract: never take them for payments that are gone. `rejectedCount` also counts those without a usable id.
- Being absent from a history is not being gone: the payment's day may have moved to before `$since`. Ask `payment()` for it.
- Never store the payer's name: ask `describe()` for the person viewing, each time.

## Failing closed

| What happens | Result |
|---|---|
| The class is not a source, has an invalid or foreign type | Left out of the registry for good (`Missing`), warned |
| The class throws while it is built | `Failed`, tried again on the next lookup. While its type cannot be read, every type nobody offers is `Failed`, since it may be that one's |
| Two classes with one type | Both left out (`Failed`), warned |
| `payment()`, `history()` or `describe()` throws | `Failed`, warned |
| `payment()` returns a payment that breaks the contract, or another one than asked | `Failed`, warned: never «no payment» |
| A payment of a history page breaks the contract, or is older than `$since` | Left out alone, warned and told in `rejectedIds` / `rejectedCount` |
| A payment twice in one history page | Both left out and told: which one is true cannot be known |
| A history page longer than asked, or whose `nextCursor` is the cursor given | `Failed` |
| `$since` is not a day | `Failed`, without asking the source |
| `describe()` returns payments not asked for | Dropped |
| A malformed description, or one with an email | Dropped and warned; nothing well formed at all is `Failed` |
| A link that is neither a site path nor https | Dropped, the title kept |
| An id that cannot be a payment's | `payment()` is read without one, without asking the source |

Warnings are logged once a day per type and reason. They name the type, the module, the class and the reason, and an exception only by its class: a message may carry what a person can see. One source failing never affects another that is offered.

## Testing

Extend `Tests\Support\Payments\PaymentSourceTestCase`, set `$moduleName` and say how to build the source, a payment, its payer's data and somebody who may see it. The test case enables the module before each test, so its provider registers the source as on a site:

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

It checks that the source is registered and read by the core, an unknown id is `null`, a payment keeps the contract and its concept names nobody, `payment()` and `history()` answer the same whoever is signed in, the history walks to the end, agrees with `payment()`, starts on the day asked for and throws on a cursor it cannot read, and `describe()` gives the name only to who may see it and contact details to nobody.

Test the notices yourself, one test per path that records, changes or annuls a payment, with the trait `Tests\Support\Payments\FakesPaymentEvents`:

```php
$this->fakePaymentEvents();
$this->fees->delete($fee->id);
$this->assertPaymentAnnounced('memberships.fee', $fee->id, PaymentNotice::Withdrawn);
```

A consumer's test puts payments in `Tests\Support\Payments\InMemoryPaymentSource` and reads them through the real reader: `install($this->app)` in `setUp()`, `put($payment, $payer)`, `remove($id)`, `letSeePayers($viewer)`, and `breakDown()` / `repair()` for `Failed`. A type nobody registers is `Missing`.
