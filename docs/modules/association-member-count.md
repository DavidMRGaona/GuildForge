# Association member count

Some pages tell the association's members how many members there are: the transparency portal, the activity report. They must all show the same figure, and a module can neither read the members module nor the role tables. This contract gives that one figure: the members register when a module keeps it, the holders of the association member role otherwise. For the rest of the module SDK, see the [module development guide](./README.md).

| Contract | Hook | What it gives |
|----------|------|---------------|
| `AssociationMemberCountProviderInterface` | `registerAssociationMemberCountProvider()` | How many members the module's register holds now |
| `AssociationMemberCountInterface` (to use, not to implement) | — | How many members there are now, from the register or the role, failing closed |

The provider lives in `App\Application\Authorization\Contracts`, the reader in `App\Application\Authorization\Services`, the result in `App\Application\Authorization\DTOs\AssociationMemberCountDTO`, the source enum in `App\Domain\Authorization\Enums` and the exception in `App\Domain\Authorization\Exceptions`. A module never asks another module how many members there are: it asks the reader.

These interfaces only count members today. Who was a member on a day, and who joined and left in a period, is another contract with the same idea of a member: [Association member history](./association-member-history.md) (core#1022). The module that offers this count should offer that history too: without it the history is unknown, never the role's.

## Reading the count

Consumers inject `AssociationMemberCountInterface` and call `current()`. It returns an `AssociationMemberCountDTO`:

- `isCounted()` true: `count` is the number of members (0 included) and `source` says where it comes from, `AssociationMemberCountSource::Register` (the register, members without an account included) or `AssociationMemberCountSource::Role` (the holders of the association member role, so only members with an account). Say which if the page can tell it apart.
- `isCounted()` false (`notConfigured()`): no module keeps a register and the site has no usable association member role (the setting holds a base role, or the role does not exist). Nobody is a member then, and that is not a count: show no figure.

Which modules offer a provider is read from their hooks as soon as each module's service provider is built, before the rest of its boot, each hook on its own. So the provider of an enabled members module whose boot fails further on stays registered and is still asked: if it cannot be built or throws, the reader throws and never counts the role; if it is built and answers, its figure is used. A hook that throws leaves the contract offered but unusable (the reader throws, and the warning names `UnreadableProviderHook` as the provider), and never takes the module's other contracts with it. A module that is never built at all (incompatible with this core, or failing in its constructor) registers nothing: the role is counted then, with `source` `role`, which is why a page showing the figure may say «según el rol de socio» when the source is not the register.

When the count cannot be told it throws `AssociationMemberCountUnavailableException`, without a cause: the provider could not be built, threw or answered a negative count; two modules offer to count; or the roles could not be read. Catch it and hide the figure: **never show a 0 for a failure**. A provider that fails is never replaced by the role in silence, since the two figures differ.

The reader is bound per request or job. Without a provider it counts in one query the accounts that hold the configured association member role and are not deactivated, anonymized or bots. That is not quite `AssociationMembershipServiceInterface::isAssociationMember()`, which also answers yes for a deactivated account that keeps the role: the count leaves those out. The active-role rules change nothing here, since the association role decides membership and no other role pauses it. The role editor refuses «Requiere doble factor» on the association role; a role marked so by other means makes the count throw rather than count holders who are not members.

Failures are logged once a day per provider and reason, with the reason (`several_providers`, `unbuildable`, `not_a_provider`, `threw`, `broke_contract`, `members_unreadable`, `role_requires_two_factor`), the contract, the provider class and its module when there is one, and the exception class only, never its message.

## Offering the count

Only the module that keeps the members register (the members module) implements `AssociationMemberCountProviderInterface::currentCount(): int` and returns its class from the provider. It is one of the contracts one module at most may offer, kept in the core's single provider registry (core#1018), like the fee schedule:

```php
public function registerAssociationMemberCountProvider(): ?string
{
    return MembersRegisterCount::class;
}
```

- Count the members now by the same rule the module uses to tell who is a member today, with or without an account on the site. Only the figure: never who they are.
- Count in one query (`count()` in SQL), never by walking members in PHP.
- Answer the same for everybody: never read the signed-in user, the session or the request. The reader is asked from queued jobs and scheduled commands.
- Throw when it cannot be read; never answer 0 for that. A negative count is a broken contract and makes the reader throw.
- Only one module may provide it: with two, neither is asked and the reader throws. The provider is built from the container on every call, so it never keeps one request's state.

## Testing

- **A module that shows the figure**: bind `Tests\Support\Authorization\FakeAssociationMemberCount` over `AssociationMemberCountInterface`: `FakeAssociationMemberCount::counted(12, AssociationMemberCountSource::Register)`, `::notConfigured()` or `::failing(AssociationMemberCountUnavailableException::providerFailed())`. It counts its `calls`.
- **The reader with a register**: the trait `Tests\Support\Authorization\FakesAssociationMemberCountProvider` gives `fakeAssociationMemberCountProvider($count, $failure)`, which makes `FakeAssociationMemberCountProvider` the only provider (answers its `count` or throws its `failure`, counts its `calls`), and `withoutAssociationMemberCountProvider()`, which leaves the role count.
- **The module that keeps the register**: extend `Tests\Support\Authorization\AssociationMemberCountProviderTestCase` (set `$moduleName`, build the provider, create a current member with or without an account and a former member). Its checks (`AssociationMemberCountProviderContractTests`) make sure the module registers the provider, the core reads its figure with the source `register`, members without an account count, former members do not, it takes one query at most and counts in SQL (`count(`), and it answers the same for a guest, a signed-in account, an association member and an administrator.
