# Private messaging

The core keeps private conversations between people (core#902) and, later, conversations about something a module owns (core#905). Modules never store or draw private messages of their own: they extend the core's messaging through contracts. This page says what the core guarantees today and what a module may and may not do.

## What the core does

- **Free conversations** between 2 and 10 accounts, with an optional title (120 characters). Anyone inside can add people (up to 10) and leave; the last one out deletes the conversation. Messages are plain text up to 4000 characters, with line breaks; http and https addresses become links on the server. Nothing is ever stored or drawn as HTML, and messages cannot be edited. One's own message can be deleted: it stays as «Mensaje borrado».
- **Who may open them** is a site setting, *Sistema → Configuración → Mensajes privados* (`messaging_open_to`): `off` (the default), any account with a public name, or only association members (both sides). Writing in a conversation that already exists does not depend on it.
- **Who may receive them**: a person (never a bot), not deactivated nor anonymized, with a public name and a public profile the writer may see (`ProfileAccessRule`). A hidden profile, or an account without one, is never found nor written to. Blocks and each person's «Quién puede escribirme» come with core#903.
- **Limits**: 5 new conversations per account within 24 hours (refilling a conversation one was left alone in counts as one); 10 messages per minute and 60 per hour per account, across every conversation.
- **Pages**: `/mensajes` (inbox, `?filtro=sin-leer`), `/mensajes/nueva?para=<profile address>`, `/mensajes/{id}` (the thread, 50 entries per page from the latest) and the envelope in the header with the conversations that have unread messages (shared prop `messaging`, `GET /mensajes/contador`).

## Privacy rules

- **Only participants read a conversation.** One rule, `ConversationAccessInterface::canRead()`, decides it for every page, endpoint and (later) notice and channel; it fails closed. Nobody else reads it, whatever their role: there is no panel resource for conversations, and an outsider gets the same 404 as for a conversation that does not exist.
- **Never anybody's account.** Answers carry public names and profile addresses (only of profiles the viewer may see), never an account id, account name or email.
- **Nothing while impersonating.** `EnsureMessagingIsAvailable` answers every `/mensajes*` route with 403 (`impersonating` for JSON, a page otherwise), and the `messaging` prop is null.
- **Never indexed or logged.** Conversations are not in the site search, activity, the media library or the editor text sources. Logs carry only `conversation_id`, `user_id` and a reason, never the text, a title or who writes to whom.
- **Anonymizing** an account (inside `UserService`'s transaction, through `MessagingErasureInterface::forget()`): every message it wrote loses its text, it leaves each free conversation (others see «Una cuenta eliminada ha salido»), conversations of modules where it was the other side are deleted, and its reads and starts go.

## What a module may do

Nothing yet beyond linking to `/mensajes`. The contracts for modules arrive with core#903 (blocks: `UserBlocksInterface`) and core#905 (a conversation about a module's thing, parties that sign as a group, the embeddable `ConversationThread.vue`, links to write to someone, closing and forgetting conversations). Until then:

- **Never read or write the `messaging_*` tables**, not even to count. They are the core's; their shape may change.
- **Never put a message's text anywhere else**: notices, mails, logs, search documents or activity facts.
- **Never show a conversation to anybody but its participants**, including administrators and moderators.
