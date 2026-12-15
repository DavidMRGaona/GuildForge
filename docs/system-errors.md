# Server errors

Server errors are kept in the site's own database, grouped by fingerprint, and whoever looks after the site hears of new ones (core#955). Nothing leaves the server: no external error service, and the error's message is never stored or sent. The details stay in the log, as before.

## What is kept

Every exception the application reports (through the exception handler, or `report()` by hand) and every queued job that fails for good is grouped by a fingerprint: the exception's class plus the first file and line of the site's own code it went through (the core or a module; files under any `vendor/` directory are skipped). The module is the one whose directory holds that file, `core` otherwise.

Each fingerprint is one row of `system_errors`:

| Column | What it holds |
|---|---|
| `exception_class`, `file`, `line`, `module` | The fingerprint; `file` is relative to the application root |
| `context_type`, `context` | Where it last happened: a route (its name, or its URI pattern without values), a job (its class) or a console command (its name) |
| `occurrences`, `first_seen_at`, `last_seen_at` | How many times and when |
| `status` | `open`, `resolved` or `ignored` |
| `pending_notice`, `notified_at`, `summarized_occurrences` | Bookkeeping of the notices |

Never stored: the message, the trace (its arguments or anything else), the request, the session or the account. The message may carry personal data, SQL with its values or tokens.

What the exception handler does not log is not an error here either: validation errors, `abort()` (every HTTP exception, 404 and 403 included), authentication and authorization failures, missing models, CSRF token mismatches.

## Written apart from the request

The table is read and written through a connection of its own, `system_errors`, which the core copies from the default connection the first time it is used. The recorder, the notices and the panel page all use it. So:

- an error that rolls back its transaction is still kept;
- an error while impersonating is kept too: the impersonation's safety net rolls back everything on the default connection, never this one (the row names no account either way);
- on PostgreSQL, the connection waits for no lock longer than 2 seconds and no statement longer than 5, so it never hangs a request;
- the connection is closed after each write, so a worker keeps no idle session open.

Nothing needs configuring. An in-memory SQLite database cannot be opened twice, so there (tests only) the default connection itself is used.

Recording never throws. If the row cannot be written (the database is down), the log gets one warning, `A server error could not be recorded.`, with the class of what failed and never the original message, and the request goes on as it would.

## Jobs and retries

The worker reports a job's exception on every failed attempt. Those reports are left out: a job counts once, when it fails for good (`JobFailed`), with the job's class as where it happened. An exception reported by hand inside a job counts as usual.

## Notices

Notices go to whoever holds `system_errors.view` (no role by default; administrators pass implicitly), in the category `core.system-errors` (bell and mail, optional, section «Gestión del sitio»), checked again when delivered. They name an error by class, module, file and line, and link to the panel page. They never carry the message.

The request or job that fails only writes the row. The scheduler sends the notices:

| Command | When | What |
|---|---|---|
| `system-errors:notify` | Every 5 minutes, without overlapping | One notice per new error and per resolved error that came back. Up to 10 within an hour; past that, a single «many new errors» notice for the rest of the hour |
| `system-errors:summarize` | Daily at 09:00 in the display zone | One notice with the open errors that happened again since the previous summary, the most repeated first (20 listed, the rest counted) |
| `system-errors:prune` | Daily | Deletes resolved or ignored errors not seen for 90 days; open ones stay |

Repetitions of an open error never notify on their own: only the daily summary counts them. An ignored error keeps counting and never notifies. Each pending notice is claimed with a conditional update before it is sent, so two sweeps never tell it twice.

The scheduler must run (`schedule:run` every minute, as for the rest of the core's tasks); without it, errors are still kept and shown, but nobody is told.

## The panel page

*Sistema → Errores* (`/admin/errores`, permission `system_errors.view`) lists the fingerprints, open ones first, with filters by status and module. The ⋯ menu of each row has «Ver detalles», «Marcar como resuelto», «Ignorar» and «Volver a abrir». A change of status is kept apart from the request's transaction too, so while impersonating (in either mode) those three actions are not offered and `SystemErrorsInterface` refuses them. Help guide: `core.panel.system-errors`.
