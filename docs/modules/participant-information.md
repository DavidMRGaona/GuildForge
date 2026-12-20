# Information for participants

Besides what the association says in every mail ([Editable mails](./editable-mails.md)), some information changes with each record: «bring your printed list to this tournament», «the game is in room 3, ring the bell». A module whose records take registrations (events, game tables, campaigns, tournaments) can offer a field **«Información para los inscritos»** on each record. The core gives the pieces every module uses, so the text is checked, stored and drawn the same everywhere: in the record's mails and on its page. For the rest of the module SDK, see the [module development guide](./README.md).

Requirement: set `requires.core` in `module.json` to the core release that introduces it (the one with core#1006).

| Piece | Where | What it does |
|-------|-------|--------------|
| `ParticipantInformation` | `App\Domain\Text` | `MAX_LENGTH` (1,000), `lines()` for a page, `isEmpty()`, `length()` |
| `ParticipantInformationLength` | `App\Http\Rules` | The field's validation, for panel and web forms (`rules()`) |
| `ParticipantInformationMail` | `App\Notifications\Support` | The highlighted block of a mail (`addTo()`, `block()`) |
| `ParticipantInformation.vue` | `@/components/records/ParticipantInformation.vue` (public API) | The block on the record's page |

## What the text is

Plain text with links, written by people who may have no panel permissions (whoever runs a table, whoever proposed an event). Never a rich editor and never HTML: nobody without panel permissions can lay out a mail that looks official.

- Up to `ParticipantInformation::MAX_LENGTH` characters (code points, a line break counting once).
- Line breaks are kept; a blank line starts a paragraph.
- A text made only of blanks, Unicode spaces (no-break, wide) and invisible characters counts as empty: no block in the mail, nothing on the page.
- Only `http` and `https` addresses with a plain host become links, never one with a user name before the host; control characters and direction marks are dropped. These are the rules of `App\Domain\Text\LinkedPlainText`, shared with the profile's «Sobre mí» and private messages.
- Everything else is drawn as text, whatever it looks like (`<b>`, `**`, `javascript:`).

Store it as written, in a nullable `text` column of the record (`participant_information`, say). The core cleans it when drawing it, so there is nothing to clean before saving.

## Who edits it and who sees it

Each module decides, following the rules of the feature:

- **Editing**: whoever manages the record in the panel and, from the site, its author or organizer at any time, also once it is published, without sending it back to review. Log the change (who and when, never the text).
- **On the page**: only people registered for the record (confirmed or on the waiting list) and its organizers. Never visitors or other members: the text may carry contact or access details. The module decides on the server and sends the lines only to them; everybody else gets an empty list, never the text.
- **In mails**: the mails of the record to the people taking part (confirmation, registration received, spot available, reminder, new campaign session), guests included. Never mails to managers.

## Validating the field

The rule counts code points and a line break once (browsers send a textarea's breaks as `\r\n`, which Laravel's `max` would count twice):

```php
use App\Http\Rules\ParticipantInformationLength;

// A form request of the site
public function rules(): array
{
    return [
        'participant_information' => ParticipantInformationLength::rules(), // nullable, string, the length
    ];
}
```

```php
use App\Domain\Text\ParticipantInformation;
use App\Http\Rules\ParticipantInformationLength;
use Filament\Forms\Components\Textarea;

// The record's panel form
Textarea::make('participant_information')
    ->label(__('my-module::filament.fields.participant_information'))
    ->helperText(__('my-module::filament.fields.participant_information_help'))
    ->rows(5)
    ->rule(new ParticipantInformationLength);
```

Leave out Filament's `maxLength()`: it counts a line break twice. A web form shows the count in code points (`[...text].length` after turning `\r\n` into `\n`) against the same maximum, which the page receives from the server rather than writing it again.

## In a mail

Read the text when the mail is built in the queue worker, never when it is queued: a reminder sent days later shows the text in force then. Add the block right before the association's text, so the record's own information comes first:

```php
use App\Application\Mail\Content\Services\EditableMailContentInterface;
use App\Notifications\Support\EditableMailMessage;
use App\Notifications\Support\ParticipantInformationMail;

public function toMail(object $notifiable): MailMessage
{
    $table = $this->tables->find($this->tableId); // read now, in the worker
    $content = app(EditableMailContentInterface::class)->for(TableConfirmedEditableMail::KEY, [/* placeholders */]);

    $mail = EditableMailMessage::subject(new MailMessage, $content, __('my-module::mail.confirmed.subject'))
        ->greeting(__('my-module::mail.greeting', ['name' => $name]))
        ->line(__('my-module::mail.confirmed.when', ['date' => $date])); // lines with data stay the module's

    ParticipantInformationMail::addTo($mail, $table?->participantInformation);

    EditableMailMessage::body($mail, $content, fn (MailMessage $mail): MailMessage => $mail->line(__('my-module::mail.confirmed.contact')));
    // … action, extra buttons, sign-off

    return $mail;
}
```

- `addTo()` adds nothing when there is nothing to draw (null, blanks, invisible characters only), so the mail needs no condition.
- The block is a panel of the mail theme, headed «Información para los inscritos». Pass another heading as the third argument (`addTo($mail, $text, __('my-module::mail.organiser_message'))`), or `''` for none.
- The HTML part carries paragraphs and links with `rel="nofollow noopener"`; the plain text part carries the same lines with links as their address. The HTML is a single line, which the mail's Markdown keeps whole, so an asterisk or an underscore stays what was written.
- `block()` gives the same as a `MailContentBlock` (empty when there is nothing to draw), for a mail that needs it apart.
- If the mail is editable, add the block with an example text in your `preview()` (`EditableMailInterface::preview()`), so the association sees where it goes.
- Mail clients (Gmail and Apple Mail above all) may turn into a link text that looks like an address and that the core left as text, more so in the plain text part. Nothing in the core can stop it; the text stays what was written.

## On the page

The controller sends the lines, and only to whoever may see them:

```php
use App\Domain\Text\ParticipantInformation;

return Inertia::render('MyModule/Tables/Show', [
    'table' => $tableDto,
    // Registered people (confirmed or waiting) and organizers only; an empty list for everybody else
    'participantInformation' => $this->access->seesParticipantInformation($table, $request->user())
        ? ParticipantInformation::lines($table->participantInformation)
        : [],
]);
```

The page draws them with the public component, which draws nothing for an empty list:

```vue
<script setup lang="ts">
import ParticipantInformation from '@/components/records/ParticipantInformation.vue';
import type { LinkedTextLines } from '@/types/linkedText';

defineProps<{ participantInformation: LinkedTextLines }>();
</script>

<template>
    <ParticipantInformation :lines="participantInformation" :heading-level="2" />
</template>
```

| Prop | Type | Default | What it does |
|------|------|---------|--------------|
| `lines` | `LinkedTextLines` (`@/types/linkedText`) | — | The lines of `ParticipantInformation::lines()` |
| `title` | `string` | «Información para los inscritos» | The heading of the block; `''` leaves it out, as in the mail (the section is then named «Información para los inscritos» for screen readers) |
| `headingLevel` | `2 \| 3 \| 4` | `2` | The heading's level in the page's outline |

Every piece is drawn as text, never with `v-html`; links carry `rel="nofollow ugc noopener"`, and only `http` and `https` addresses are linked, whatever the lines say. The block is a `<section>` labelled by its heading.

## Testing

- The form refuses `ParticipantInformation::MAX_LENGTH + 1` characters and accepts the maximum with line breaks sent as `\r\n`.
- The page sends the lines to a confirmed and a waiting registration and to an organizer, and an empty list to a visitor, another member and a cancelled registration.
- The mail carries the text read when it is built: change the record after queueing it and check the new text is the one sent; with no text, the mail has no block.
