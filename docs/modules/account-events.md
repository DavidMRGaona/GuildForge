# Account and role events

A module that mirrors accounts in another system (the forum bridge is the first) has to hear about account and role changes as they happen, not at the next sign-in. The core publishes them as domain events. For the rest of the module SDK, see the [module development guide](./README.md).

Requirement: set `requires.core` in `module.json` to the core release that introduces them (the one with core#461; `RoleDeleted` and `UserActiveRolesChanged` come with core#466, a later one, and `UserEmailVerified` after core 3.120.0). An older core only has `UserProfileUpdated` (from the person's own profile), `UserLoggedIn`, `UserLoggedOut` and `AssociationRoleLost`.

## Guarantees

- All live in `App\Domain\Events`, are `final readonly` and carry only ids and names (no personal data).
- Dispatched with `DB::afterCommit()`: a rolled back change dispatches nothing, and inside a transaction they fire when the outermost one commits.
- Once per change, and only when something really changed: assigning a role already held, saving a form without changes or syncing the same permissions dispatches nothing. The exception is `UserEmailVerified`: two requests at once for the same link may each announce it.
- They only announce what already happens: no event changes the roles logic, the authorization cache or the role history.
- Authorization cache: the cache is invalidated before the event, except in `users:assign-member-role`, which invalidates once at the end of the run. Take roles and permissions from the payload, not from the cache.
- Listen with an ordinary listener (`Event::listen()` in the provider, or `make:module-listener`); queue it when the work leaves the request.
- A listener that fails never undoes the change nor shows anybody an error: the failure is logged with the account's or role's id and its class, never its message, and the event is not sent again. A synchronous listener that throws also stops the ones after it, so queue the work: then it is tried again. `UserAnonymized` is the exception: whoever anonymizes the account gets the error, since a module may still keep a copy of the person's data. The account is already anonymized by then.

## The events

| Event | Payload | Dispatched when |
|---|---|---|
| `UserAnonymized` | `userId` | An account is anonymized (`UserService::anonymize()` and `anonymizeWithContentTransfer()`, so also from the panel). Personal data and every role are already gone, and so are the notices other people got because of the account (their notification-centre rows with it as `actorId` and the daily-digest lines that name it: core#537). |
| `UserRolesChanged` | `userId`, `rolesBefore`, `rolesAfter` | The roles stored for an account change: `assignRole()`, `removeRole()`, `syncRoles()` (user form of the panel included, also when creating an account), the holder limit dropping roles after a restore and `users:assign-member-role` (one event per account). |
| `RolePermissionsChanged` | `roleId`, `roleName`, `permissionsBefore`, `permissionsAfter` | The permissions of a role change: `RoleService` (`update`, `assignPermissions`, `syncPermissions`, so also `RolePermissionGrants` in migrations) and the role form of the panel. |
| `RoleDeleted` | `roleId`, `roleName`, `permissions`, `holderIds` | A role is deleted (`RoleService::delete()` and the panel's delete actions). One event per deletion, with the role as it was (permission keys, sorted) and the ids of every account that held it, deactivated ones included. Its holders get no `UserRolesChanged`: revoke what the role granted from `holderIds`. Take the ids in chunks if the role has many holders. |
| `UserActiveRolesChanged` | `userId`, `rolesActivated`, `rolesPaused` | Roles turn on or off for an account without being granted or taken away. Roles that require the association member role: the association member role setting changes (accounts that stop or start being members), or a role gains or loses «Requiere ser socio» (its holders who are not members). Roles that require two-factor authentication (core#772): the account turns it on or off or the administration resets it, or a role gains or loses «Requiere doble factor» (its holders who have it off). A role that also waits for the other requirement is not announced, since it did not really turn on or off. One event per affected live account, only when something really turned on or off. The roles stored for the account do not change, so there is no `UserRolesChanged`. |
| `UserDeactivated` | `userId` | An account is deactivated (soft deleted), from wherever: the panel, or its owner deleting it (core#1057), who has some days to change their mind, so erase nothing on it. One the panel deactivated may be kept for years, and is [anonymized](./personal-data.md#accounts-the-administration-deactivated) later (core#1265). A permanent deletion does not dispatch it. |
| `UserRestored` | `userId` | A deactivated account is restored, from the panel or by its owner cancelling its deletion. Roles dropped because they filled up meanwhile come afterwards as a `UserRolesChanged`. |
| `UserEmailVerified` | `userId` | The address the account has now has just been verified: the link sent on registering (or sent again) was followed, the link sent to a new address was followed (also when the account was already verified at the old one), or the panel created the account marked as verified. Never for an address that already was verified, nor for a rolled back change. See [Waiting for a verified address](#waiting-for-a-verified-address). |
| `UserProfileUpdated` | `userId` | Already existing. Now also when the panel's user form changes `name`, `display_name`, `email` or `avatar_public_id`; saving only roles, a password or nothing does not dispatch it. `users:move-profile-pictures` dispatches it too, for each account whose picture it moves to another address. |
| `UserPasswordChanged` | `userId` | The account has a new password: changed by its owner in the profile, set with the link of a forgotten one or by the administration in the panel's user form (these two since core#1058). |

Role lists are role **names**, sorted, and are the roles stored for the account, inactive ones included (the same view as the role history). An inactive role (one that requires the association member role) still counts. Permission lists are permission keys, sorted.

## What does not come through

- Anonymizing: the roles it removes come with `UserAnonymized`, not as `UserRolesChanged`.
- Creating or renaming a role.
- Deleting a role: it comes as one `RoleDeleted`, not as a `UserRolesChanged` per holder.
- Changing the association member role, a role's requirement or one's two-factor authentication: it comes as `UserActiveRolesChanged`, not as `UserRolesChanged`, because the stored roles stay the same. Changes made outside the panel (a seeder, tinker, a migration that writes `roles.requires_association_member` or `roles.requires_two_factor`) are not announced.
- Creating an account from the panel: it dispatches `UserRolesChanged` (it gets `member`), not `UserProfileUpdated`.

## Waiting for a verified address

Anything a module does with an address on the person's behalf (subscribing it to a list, sending it to another service) waits until the address counts as verified. `UserEmailVerified` says when. Nearly always the person has followed a link sent to that address, which proves it is theirs. The one exception is an account created from the panel with «Marcar el correo como verificado» ticked: there somebody of the administration says so, and nobody has proved anything.

- It carries no address. Read the account when the listener runs and use the address it has then: it may have changed again, or the account may be deactivated, gone or anonymized. An anonymized account keeps `email_verified_at`, so check that `anonymized_at` is null and never use the made-up address it has.
- It can come more than once for the same account, for two different reasons. The person verified another address: that is a real change, and the listener acts on the new one. Or two requests at once for the same link both announced it: nothing changed. So the listener is idempotent for the address the account has now, not for the account.
- It never comes for an account whose person follows no link, unless the panel created it as verified. A site that does not require verification keeps such accounts working, so what waits for this event may wait for ever.
- Like the rest, it is not dispatched while impersonating: the change is undone with the request.

## Example

```php
use App\Domain\Events\UserAnonymized;
use App\Domain\Events\UserRolesChanged;
use Illuminate\Support\Facades\Event;

Event::listen(UserAnonymized::class, MirrorAnonymizedAccount::class);

Event::listen(UserRolesChanged::class, static function (UserRolesChanged $event): void {
    $added = array_diff($event->rolesAfter, $event->rolesBefore);
    $removed = array_diff($event->rolesBefore, $event->rolesAfter);
    // ...
});
```
