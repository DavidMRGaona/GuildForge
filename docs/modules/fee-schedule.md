# Fee schedule

The association's fees are kept by a module (memberships), but other modules want to show them: the transparency portal tells members how much they pay and how often. A module never reads another module, so this contract lets the module that keeps the fees offer the ones in force, and lets any consumer read them without knowing which module that is. For the rest of the module SDK, see the [module development guide](./README.md).

| Contract | Hook | What it gives |
|----------|------|---------------|
| `FeeScheduleProviderInterface` | `registerFeeScheduleProvider()` | The fees in force, from the one module that keeps them |
| `FeeScheduleInterface` (to use, not to implement) | — | The fees in force, failing closed |

The contracts live in `App\Application\Association\Fees\Contracts` and `…\Services`, the DTOs in `App\Application\Association\Fees\DTOs` and the periods in `App\Domain\Association\Fees\FeePeriod`. A module never asks another module for its fees: it asks the reader.

## One provider at most

Unlike sources, which the core joins, a fee schedule has a single source of truth. One module at most may offer it: when two modules register a provider, **neither counts** and the fees are unavailable, so the answer never depends on the order modules load. The site logs it once a day (`several_providers`, naming both modules).

The hook is read as soon as the module's provider is built, before the module registers or boots anything else, so a module that fails further on still counts as offering the contract: the reader sees a broken provider and answers `Unavailable` (or reads it, when its classes still work), never as if the module were missing. Each single-provider hook is read on its own: a hook that throws leaves its contract offered but unusable (`Unavailable`, warned as `unbuildable` with `UnreadableProviderHook` as the provider) and never costs the module its other contracts. The one limit: a module that is never built (rejected as incompatible, or whose provider's constructor throws) registers nothing. That case shows on the panel's banner of rejected modules and in the error log.

The mechanism is generic: `SingleProviderRegistryInterface` (in `App\Application\Modules\Services`) keeps, per contract, the class each module registered, never instances, and the reader of each contract resolves its provider through `App\Infrastructure\Modules\SingleProviders\SingleProvider`. Another contract of this kind only adds its interfaces, its hook (one line in `ModuleLoader::registerProviderSingleProviders()`) and its reader. `resolve()` gives `null` both when nobody offers the contract and when the provider is broken; a reader that must tell those apart (a fallback only for a site without the module) asks `isOffered()` first.

## Offering the fees

A provider implements `FeeScheduleProviderInterface::currentFees(): list<CurrentFeeDTO>` and is returned from the provider:

```php
public function registerFeeScheduleProvider(): ?string
{
    return MembershipFeeScheduleProvider::class;
}
```

- Report the fees in force now, in the order they should be shown; an empty list when there are none (never throw for that). A fee that expired, is not valid yet or was withdrawn is left out.
- `CurrentFeeDTO` takes:
  - `label`: what the fee is called. Kept on one line without control or format characters and cut to 120 characters; empty after cleaning throws.
  - `amountCents`: an integer in the currency's minor unit, 0 for a free fee; negative throws.
  - `currency`: an ISO 4217 code of three capital letters (`EUR`); anything else throws.
  - `period`: a `FeePeriod` case: `CalendarYear`, `AcademicYear`, `TwelveMonths` (counted from joining), `Monthly` or `OneOff`. The list is closed: map the module's own periods onto these. `label()` gives the translated name.
  - `memberType`: optional, who the fee applies to (`Estudiante`), cleaned like the label and cut to 60 characters; `null` means every member. A member type given but empty after cleaning throws, so a reduced fee with a broken text never passes for the general one.
- Only fees: never a member, a payment or anything about a particular person.
- Answer the same for everybody: never read the signed-in user, the session or the request. The reader may be asked from queued jobs and scheduled commands.
- The core builds the provider on every call: never bind it as a singleton holding state, and never inject `FeeScheduleInterface` into it (the reader would ask the provider, which asks the reader, without end).

The DTO throws `InvalidFeeException` when it breaks a rule, and PHP a `TypeError` when it is given a value of the wrong type; the reader catches both and the fees are unavailable (`broke_contract`). Anything else the provider throws is `threw`.

## Reading the fees

Consumers inject `FeeScheduleInterface` and call `currentFees()`. It never throws and returns a `FeeScheduleResultDTO`:

- `outcome` is `Read` when the provider answered, `Unavailable` otherwise: no module offers the fees, two do, the provider cannot be built, does not implement the contract, throws or answers something other than a list of `CurrentFeeDTO`. **Only `Read` is an answer.** An `Unavailable` result has no fees and must never be shown or taken as "no fees": say the fees cannot be shown right now, or leave the section out.
- `fees`: the provider's fees in its order. A `Read` result with no fees means the association has none in force.
- `isRead()` is a shortcut for the outcome.

The reader is bound per request or job and builds the provider on every call. Problems are logged once a day per provider and reason, with the contract, the reason (`several_providers`, `unbuildable`, `not_a_provider`, `threw`, `broke_contract`) and, for one provider, its class (`provider`), its module (`module`) and the exception class only, never its message. With several providers the warning names them all in `providers` (`module: class, …`) instead. A site without a provider logs nothing: that is not a fault.

## Testing

- `Tests\Support\Association\Fees\FakeFeeScheduleProvider` answers the fees it was given (or throws the `?Throwable $failure` it was given) and counts its `$calls`.
- The trait `FakesFeeSchedule` (in any `Tests\TestCase`) makes the fake the only provider with `fakeFeeSchedule($fees, $failure, $module)` and returns it; `withoutFeeSchedule()` leaves the site without one. Consumers test both outcomes with it.
- The module that offers the fees extends `FeeScheduleProviderTestCase` (a `ModuleTestCase` that enables the module) with `$moduleName`, and says how to build its provider and its fees (`feeScheduleProvider()`, `createCurrentFee()`, `createFeeNotInForce()`). The checks, in `FeeScheduleProviderContractTests`, make sure the module registers the provider, the core reads it, no fees are read as an empty list (never a failure), fees not in force are left out and the answer is the same for a guest, a signed-in account, an association member and an administrator.
