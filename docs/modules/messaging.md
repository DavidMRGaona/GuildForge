# Private messaging

The core keeps private conversations between people (core#902) and, later, conversations about something a module owns (core#905). Modules never store or draw private messages of their own: they extend the core's messaging through contracts. This page says what the core guarantees today and what a module may and may not do.

## What the core does

- **Free conversations** between 2 and 10 accounts, with an optional title (120 characters). Anyone inside can add people (up to 10) and leave; the last one out deletes the conversation. Messages are plain text up to 4000 characters, with line breaks; http and https addresses become links on the server. Nothing is ever stored or drawn as HTML, and messages cannot be edited. One's own message can be deleted: it stays as «Mensaje borrado».
- **Who may open them** is a site setting, *Sistema → Configuración → Mensajes privados* (`messaging_open_to`): `off` (the default), any account with a public name, or only association members (both sides). Writing in a conversation that already exists does not depend on it.
- **Who may receive them**: a person (never a bot), not deactivated nor anonymized, with a public name and a public profile the writer may see (`ProfileAccessRule`). A hidden profile, or an account without one, is never found nor written to. Nobody who blocked the writer receives anything from them, and each person's «Quién puede escribirme» (*Ajustes de la cuenta → Mensajes*) decides: anyone (the default), only association members, or nobody outside the conversations of activities. Conversations that already exist go on whatever the preference.
- **Blocks** (core#903) are one-way and silent: the blocked person is never told, cannot open a free conversation with whoever blocked them, add them to one or write in a free conversation they share, and every refusal reads like any other (it never says who blocked whom). They count only in free conversations. A person blocks from a profile address, from the «⋯» of a conversation between two, and unblocks from *Ajustes de la cuenta → Mensajes*.
- **Limits**: 5 new conversations per account within 24 hours (refilling a conversation one was left alone in counts as one); 10 messages per minute and 60 per hour per account, across every conversation.
- **Notices** (core#904): each reader but the author gets **one notice per conversation until they read it**, by mail and in the bell (category `core.messages`, optional, section «Cuenta», push suggested, never in the daily digest). The notice is claimed in `messaging_reads.notified_through` by one conditional statement, after the commit, in a queued job, so several messages in a row or two at once never notify twice; reading the conversation (opening it, or a page of it) re-arms it and marks its bell rows read for that person only. Being added to a conversation sends its own notice. Notices say who wrote and, when it has one, the conversation's title («Ana ha escrito en «Partida»»), never the text of any message; the mail is sent from the site with no `Reply-To`, names escaped, a «Abrir la conversación» button and the line «Por privacidad, el mensaje no va en este correo». Each conversation is a mail subject (`core.conversation`), muted from the mail's footer or from the thread's «⋯» («Silenciar»); the last one out forgets its notices and mutes. Its bell rows are private (`SiteNotificationDTO::$private`), so they are not there at all while impersonating.
- **Pages**: `/mensajes` (inbox, `?filtro=sin-leer`), `/mensajes/nueva?para=<profile address>`, `/mensajes/{id}` (the thread, 50 entries per page from the latest) and the envelope in the header with the conversations that have unread messages (shared prop `messaging`, `GET /mensajes/contador`).

## Privacy rules

- **Only participants read a conversation.** One rule, `ConversationAccessInterface::canRead()`, decides it for every page, endpoint and (later) notice and channel; it fails closed. Nobody else reads it, whatever their role: there is no panel resource for conversations, and an outsider gets the same 404 as for a conversation that does not exist.
- **Never anybody's account.** Answers carry public names and profile addresses (only of profiles the viewer may see), never an account id, account name or email.
- **Nothing while impersonating.** `EnsureMessagingIsAvailable` answers every `/mensajes*` route with 403 (`impersonating` for JSON, a page otherwise), and the `messaging` prop is null.
- **Never indexed or logged.** Conversations are not in the site search, activity, the media library or the editor text sources. Logs carry only `conversation_id`, `user_id` and a reason, never the text, a title or who writes to whom.
- **Anonymizing** an account (inside `UserService`'s transaction, through `MessagingErasureInterface::forget()`): every message it wrote loses its text, it leaves each free conversation (others see «Una cuenta eliminada ha salido»), conversations of modules where it was the other side are deleted, and its reads, starts, blocks (made and received) and preference go.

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

## What a module may do

Beyond blocks, nothing yet but linking to `/mensajes`. The contracts for a conversation about a module's thing, parties that sign as a group, the embeddable `ConversationThread.vue`, links to write to someone, and closing and forgetting conversations arrive with core#905. Until then:

- **Never read or write the `messaging_*` tables**, not even to count. They are the core's; their shape may change.
- **Never put a message's text anywhere else**: notices, mails, logs, search documents or activity facts. The core's own notices name the author and the conversation's title, never what was written.
- **Never notify about the core's conversations yourself**: the core sends the notices (one until read) and the bell rows are private.
- **Never show a conversation to anybody but its participants**, including administrators and moderators.
