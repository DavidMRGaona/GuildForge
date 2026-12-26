# Private messaging

The core keeps private conversations between people (core#902) and conversations about something a module owns (core#905). Modules never store or draw private messages of their own: they extend the core's messaging through contracts. This page says what the core guarantees today and what a module may and may not do.

## What the core does

- **Free conversations** between 2 and 10 accounts, with an optional title (120 characters). Anyone inside can add people (up to 10) and leave; the last one out deletes the conversation. Messages are plain text up to 4000 characters, with line breaks; http and https addresses become links on the server. Nothing is ever stored or drawn as HTML, and messages cannot be edited. One's own message can be deleted: it stays as «Mensaje borrado».
- **Who may open them** is a site setting, *Sistema → Configuración → Mensajes privados* (`messaging_open_to`): `off` (the default), any account with a public name, or only association members (both sides). Writing in a conversation that already exists does not depend on it.
- **Who may receive them**: a person (never a bot), not deactivated nor anonymized, with a public name and a public profile the writer may see (`ProfileAccessRule`). A hidden profile, or an account without one, is never found nor written to. Nobody who blocked the writer receives anything from them, and each person's «Quién puede escribirme» (*Ajustes de la cuenta → Mensajes*) decides: anyone (the default), only association members, or nobody outside the conversations of activities. Conversations that already exist go on whatever the preference.
- **Blocks** (core#903) are one-way and silent: the blocked person is never told, cannot open a free conversation with whoever blocked them, add them to one or write in a free conversation they share, and every refusal reads like any other (it never says who blocked whom). They count only in free conversations. A person blocks from a profile address, from the «⋯» of a conversation between two, and unblocks from *Ajustes de la cuenta → Mensajes*.
- **Limits**: 5 new conversations per account within 24 hours (refilling a conversation one was left alone in counts as one); 10 messages per minute and 60 per hour per account, across every conversation.
- **Notices** (core#904): each reader but the author gets **one notice per conversation until they read it**, by mail and in the bell (category `core.messages`, optional, section «Cuenta», push suggested, never in the daily digest). The notice is claimed in `messaging_reads.notified_through` by one conditional statement, after the commit, in a queued job, so several messages in a row or two at once never notify twice; reading the conversation (opening it, or a page of it) re-arms it and marks its bell rows read for that person only. Being added to a conversation sends its own notice. Notices say who wrote and, when it has one, the conversation's title («Ana ha escrito en «Partida»»), never the text of any message; the mail is sent from the site with no `Reply-To`, names escaped, a «Abrir la conversación» button and the line «Por privacidad, el mensaje no va en este correo». Each conversation is a mail subject (`core.conversation`), muted from the mail's footer or from the thread's «⋯» («Silenciar»); the last one out forgets its notices and mutes. Its bell rows are private (`SiteNotificationDTO::$private`), so they are not there at all while impersonating.
- **Reports** (core#906): any reader may report somebody else's message still shown, once per message, with a reason (`ReportReason`: spam, offensive, harassment, personal_data, other) and an optional note of 500 characters, from the message's menu (`POST /mensajes/entradas/{entry}/denuncias`, limiter `messages-reports`, 10 a minute and 60 an hour). The report keeps a **frozen copy** in `messaging_reports.context`: the message and up to three entries on each side, as they were (no text for one already deleted or hidden), with signers by reference; names are read when the copy is shown. Whoever holds `messages.moderate` (no default role) is told in the bell for every report and by mail only for the first open report of a message (category `core.message-reports`, optional, section «Gestión del sitio»), never with the text, the note or who reported, and never the author of the message. The panel page *Comunicación → Mensajes denunciados* (`MessageReportsPage`, slug `mensajes-denunciados`) shows only that copy, never the conversation, and never the reports about the viewer's own messages; each decision has a dialog and a required box: hide the message (its text goes, «Mensaje ocultado por la moderación» shows, the reason reaches only its author, in a notice and as `EntryDTO::$hiddenReason`, every open report of it is resolved), resolve without action, or withdraw private messages from the author for 1 to 90 days (`messaging_restrictions`; only from an account the moderator could edit, `RoleGrantPolicy::canManageAccount()`): the account keeps reading but writes nowhere and opens nothing, free or context conversations alike (refusal `barred`), until the time is up or somebody gives them back (`MessageModerationInterface::giveBack()`, `messaging_restrictions.ended_at`). A decision applies only to a report still open, so two moderators never overwrite each other. `messages:prune` deletes resolved reports and withdrawals that ended more than 180 days ago. Logs carry `actor_id`, `report_id` and `user_id` only.
- **Whoever is decided about is told why** (core#1317, Digital Services Act, art. 17): the author of a hidden message, and whoever private messages are withdrawn from or given back to before the day, by mail and in the bell (`App\Notifications\Moderation\*`, mandatory category `core.decisions`, private rows). The notice says what was decided, the reason, until when and how to ask for a review (`legal_entity_email`, else `contact_email`), never who decided it, that there was a report, who made it, the text or the conversation's title.
  - The reason is a `DecisionReason` (`App\Domain\Moderation`): checked by the service too, blank or longer than 500 characters throws `InvalidDecisionReasonException` and nothing is done. The panel offers usual ones (`App\Filament\Support\DecisionReasonFields`).
  - `DecisionNotices::tell()`, after the commit, queues one `DeliverDecisionNoticeJob` per channel, all in one insert: either both wait or none does, and each is tried again on its own, so a mail that fails never repeats the bell. Only ids wait in the queue.
  - `hide()`, `restrict()` and `giveBack()` answer a `ModerationOutcome`: `DoneWithoutTelling` when the notice could not even wait in the queue, and the panel says so.
  - Everything is read again on delivery, in `shouldSend()`: the bell's channel drops a notice that fails while it is built, without a retry. Nothing goes to a deactivated or anonymized account or a bot, while impersonating, about a message its author had deleted already, nor about a withdrawal that ended. `told_at` is written in the same conditional update that checks the withdrawal is still in force, before the notice leaves: only whoever was told hears that they have their messages back.
  - Reasons of withdrawals from before were notes for the moderation: without `for_person` they are never told, and the copy of the person's data only says that there is one.
- **Real time** (core#907, optional like every channel of core#493): `core.conversations.{conversation}` says `entry.created {number}` (a message or a note) and `entry.changed {number}` (deleted or hidden); `core.messages.{user}` says `inbox.changed`, with nothing else, to every reader when an entry is written and to the reader alone when they read or leave. Only numbers travel: the page asks for the entries through its usual request. Whoever may read the conversation listens (`canRead()`, members of a party now included), each account only to its own inbox, nobody while impersonating. The channel names reach the page through `messaging.channel`, the thread's `channel` and the answer to a context's first message, null with real time off. Without real time, or while it is not live, an open thread asks every 15 seconds while visible and the envelope keeps the bell's rhythm. Published only by `MessagingRealtime` (Infrastructure); no «typing…», whispers or presence.
- **Pages**: `/mensajes` (inbox, `?filtro=sin-leer`), `/mensajes/nueva?para=<profile address>`, `/mensajes/{id}` (the thread, 50 entries per page from the latest) and the envelope in the header with the conversations that have unread messages (shared prop `messaging`, `GET /mensajes/contador`).

## Privacy rules

- **Only participants read a conversation.** One rule, `ConversationAccessInterface::canRead()`, decides it for every page, endpoint, notice and real-time channel; it fails closed. Nobody else reads it, whatever their role: there is no panel resource for conversations, and an outsider gets the same 404 as for a conversation that does not exist. The one exception is a report: the moderation sees the frozen copy a participant chose to send, nothing else of the conversation.
- **Never anybody's account.** Answers carry public names and profile addresses (only of profiles the viewer may see), never an account id, account name or email.
- **Nothing while impersonating.** `EnsureMessagingIsAvailable` answers every `/mensajes*` route with 403 (`impersonating` for JSON, a page otherwise), and the `messaging` prop is null.
- **Never indexed or logged.** Conversations are not in the site search, activity, the media library or the editor text sources. Logs carry only `conversation_id`, `user_id` and a reason, never the text, a title or who writes to whom.
- **Anonymizing** an account (inside `UserService`'s transaction, through `MessagingErasureInterface::forget()`): every message it wrote loses its text, it leaves each free conversation (others see «Una cuenta eliminada ha salido»), conversations of modules where it was the other side are deleted, and its reads, starts, blocks (made and received) and preference go, together with the reports it made, the reports about its messages and its withdrawals; its words leave the frozen copies of other reports too.

## Blocks for modules: `UserBlocksInterface`

`App\Application\Messaging\Services\UserBlocksInterface` is the core's list of blocks, for modules that let people ignore others (the forum's «Ignorar»). Account ids are UUIDs, read in lower case.

| Method | What it does |
|---|---|
| `block(blockerId, blockedId, ?at)` | Blocks; nothing happens for oneself or an existing block |
| `unblock(blockerId, blockedId)` | Unblocks |
| `blockedBy(blockerId)` | Everybody the account blocked, latest first |
| `blockedAmong(viewerId, ids)` | Who, among the ids, the viewer blocked (one query for a page of authors) |
| `blockersOf(blockedId, among)` | Who, among the ids, blocked the account |
| `allBlockersOf(blockedId)` | Everybody who blocked the account |
| `forget(accountId)` | Deletes every block made or received |

While impersonating, writes do nothing and reads answer empty: nobody blocks, or learns the blocks of, somebody else. Anonymizing an account already forgets its blocks; a module never needs a listener for that.

From the browser, a module page blocks and unblocks through the core's routes (same answers for the module's JSON calls: 204, or 422 `errors.handle` for an address the person may not see or that does not exist, alike):

- `POST /mensajes/bloqueos` with `{handle}` (a profile address);
- `DELETE /mensajes/bloqueos/{handle}`;
- `GET /mensajes/bloqueos` (the person's own list, with opaque keys, never account ids).

A module never shows anybody whom someone blocked, and never tells the blocked person.

## Conversations about a module's thing (core#905)

A module lets people talk privately about one of its things («a request to join a campaign») without keeping messages of its own. The core keeps **one conversation per thing**, opens it with the first message, stores and draws everything, sends the notices and decides who reads. Needs core ≥ the release with #905; set `requires.core` to it.

### The context: `ConversationContextInterface`

`App\Application\Messaging\Contracts\ConversationContextInterface`, returned from `registerConversationContexts()`:

| Method | What it answers |
|---|---|
| `type()` | `<module>.<thing>` (site block key rules, ≤ 64), starting with the module's name; stable for ever |
| `label()` | The kind of thing, translated («Solicitud de campaña»): the inbox and the thread show it |
| `participants(contextId)` | `list<ParticipantRef>`: accounts (`ParticipantRef::account($uuid)`) and parties (`ParticipantRef::party($type, $id)`). Asked only when the conversation is opened; empty or throwing opens nothing |
| `isOpen(contextId)` | Whether people may still write (the request is pending). Asked on every write |
| `describe(contextId, viewerId)` | `ConversationContextDTO(title, ?url)` for that reader («Tu solicitud a «La tumba»» / «Solicitud de Ana a «La tumba»»). It only presents: it never decides who reads. Null shows «Conversación no disponible» with no link |
| `mailCategory(ParticipantRef)` | The module's registered mail category for notices to that participant |
| `maxBodyLength()` / `maxMessages()` | Characters per message (≤ 4000) and messages per conversation (null: no limit) |
| `closedReasonLabel(reason)` | The text of a key given to `close()` («La solicitud se aceptó»), null if unknown |

`contextId` is 1–191 characters (`ActivityIdentifierRule::stableId()`); UUIDs in lower case.

**The thing decides who takes part, never whoever writes first.** Only an account the context names, or a member now of a party it names, can open the conversation and write in it; anybody else gets the same 404 as a conversation that does not exist. Who reads is decided by taking part alone: the inbox, the counter and the thread never ask the module. To stop somebody reading, take them out of the party, `close()` it (they keep reading, nobody writes) or `forget()` it (it is gone).

**Failing closed.** A type nobody offers now (the module disabled or uninstalled), an exception or a malformed answer leave the conversation read-only for its readers, titled «Conversación no disponible», without a link and without notices; nothing new is opened. Warnings, once a day (`messaging:warned:`), name the type, the question and an exception's class only.

Writing needs, besides a reader: the conversation open, `isOpen()` true, room left under `maxMessages()`, and somebody on another side who could read it (otherwise «Ahora mismo nadie puede leer esta conversación», `nobody_to_read`). Blocks and public names do not apply here: the module decides.

### Parties: `ConversationPartyInterface`

A group of accounts that takes part as one («the direction of a campaign»), returned from `registerConversationParties()`:

| Method | What it answers |
|---|---|
| `type()` | `<module>.<thing>`, starting with the module's name |
| `members(partyId)` | The accounts that form it now (UUIDs). Read at each moment |
| `partiesOf(userId)` | The parties of this type the account belongs to now (for the inbox and counters) |
| `label(partyId)` | How it signs before the other side |
| `noticeRecipients(partyId)` | Which members get notices **by mail**; the bell and push go to every member |

- A new member reads the whole history; one who leaves reads nothing more from that moment.
- Bots, deactivated and anonymized accounts are left out of every list. A party that throws or whose type nobody offers has no members: nobody of it reads, writes or is told, and the other side sees «Participante no disponible».
- **Signatures.** The other side sees the party's label, never which account wrote. The other members of the party see the label and «Escrito por Luis». Whoever wrote sees «Tú (como La dirección de la campaña)». Answers never carry the account behind a party to the other side.

### What the module calls: `ConversationServiceInterface`

| Method | What it does |
|---|---|
| `open(type, contextId): ?ConversationId` | Idempotent: the existing conversation, or a new one with `participants()`. Rarely needed: the first message opens it. Null while impersonating, for a type nobody offers, or without participants |
| `close(type, contextId, reason)` | Read-only with a «La conversación se ha cerrado» note; `reason` is a key read back through `closedReasonLabel()`. Call it after the commit (a listener of the module's own event); it never throws |
| `forget(type, contextId)` | Deletes it with its entries, reads, notices and mutes. Call it when the thing is deleted |
| `forgetType(type)` | Deletes every conversation of the type: when the module is uninstalled with its data |

All of them do nothing while somebody impersonates. Closed conversations are deleted 180 days after closing (`messages:prune`, daily). Anonymizing an account deletes whole the context conversations where it was a participant account.

The optional event `App\Domain\Messaging\Events\ConversationEntryPosted(conversationId, number, ?contextType, ?contextId)` (ids only, after the commit) lets a module mark its own list.

### Embedding the thread

On the server, `ConversationViewInterface::forContext($type, $contextId, $viewer)` gives a `ConversationHandleDTO` for that viewer (null when they do not take part, while impersonating, for a type nobody offers, or on any failure). Pass its `toArray()` as a prop:

```php
'conversation' => app(ConversationViewInterface::class)
    ->forContext('my-module.request', $request->id, $user)
    ?->toArray(),
```

```vue
<script setup lang="ts">
import ConversationThread from '@/components/messaging/ConversationThread.vue';
import type { ConversationHandle } from '@/types/messaging';

defineProps<{ conversation: ConversationHandle | null }>();
</script>

<template>
    <ConversationThread v-if="conversation" :handle="conversation" compact />
</template>
```

`ConversationThread.vue` is public API. It loads the entries, marks read what it shows once it is seen (opening the module's page counts as reading), sends the first message to `POST /mensajes/contexto/{type}/{contextId}` (which opens the conversation) and the next ones to the conversation, shows how the viewer signs, the messages left and why they cannot write. What others write arrives by itself (core#907): with real time live it follows the conversation's channel (the handle's `channel`, or the one the first message's answer names), otherwise it asks every 15 seconds while the tab is visible; each time the channel turns live (the first time, or after any drop) it asks for what came meanwhile. Props: `handle`, `labelForOther` (a signature for others' messages the server leaves unnamed) and `compact`. If anything inside it fails, it is not drawn and the console says why.

`/mensajes` lists these conversations too, with the context's label, and `/mensajes/{id}` shows the label, a link to the thing and why it was closed.

### Notices

Each reader on another side from the writer gets one notice until they read the conversation, as in free conversations, with the category `mailCategory()` gives for the participant they read as; the mail only reaches a party's `noticeRecipients()`. Titles name the thing as `describe()` tells it to that reader: «La dirección de la campaña te ha escrito: Tu solicitud a «La tumba»», or towards a party «Ana ha contestado: Solicitud de Ana a «La tumba»». A message a party signs has no `actorId`, so the bell never gives away who wrote. The thread offers «Silenciar» only when that category is optional.

### «Enviar un mensaje» links

`MessagingLinksInterface::startUrlsFor($viewer, $userIds)` gives `/mensajes/nueva?para=<profile address>` for each account (up to 100) the viewer could open a free conversation with now, the same rule as the recipients, and null for the rest: while impersonating, with the setting off, when somebody blocked, or without a profile the viewer may see. One call per page; it fails closed. The public profile and the profile card (`messageUrl`, last and optional in `ProfileHeaderDTO` and `ProfileCardDTO`) use it.

### Tests

Extend `Tests\Support\Messaging\ConversationContextTestCase` (set `$moduleName`, build the context and a thing with participants); the contract checks are in `ConversationContextContractTests`. `FakeConversationContext` and `FakeConversationParty` are doubles to fill and bind with `$this->app->instance()`.

## What a module may never do

- **Never read or write the `messaging_*` tables**, not even to count. They are the core's; their shape may change.
- **Never put a message's text anywhere else**: notices, mails, logs, search documents or activity facts. The core's own notices name the author and the conversation's title, never what was written.
- **Never notify about the core's conversations yourself**: the core sends the notices (one until read) and the bell rows are private. Nor publish on the core's channels (`core.conversations.*`, `core.messages.*`): the core announces every entry itself.
- **Never show a conversation to anybody but its participants**, including administrators and moderators, and never decide who reads in `describe()`. Reports and their copies are the core's alone: a module never reads them nor offers a moderation of its own for private messages.
- **Never let somebody write around a withdrawal**: an account whose private messages were withdrawn is refused (`barred`) by the core's own calls; a module that needs a message from that person asks again later rather than writing for them.
