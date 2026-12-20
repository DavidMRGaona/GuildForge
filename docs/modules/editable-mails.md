# Editable mails

The association can change parts of the mails the site sends from **Sistema → Configuración → Contenido de los correos**: the subject, a block of its own text that replaces the module's general lines, the sign-off, the main button and up to two extra buttons. A module declares which of its mails can be changed and which parts; the core stores what the association wrote, draws the panel page with its preview and test mail, and gives each mail its content when it is built in the queue worker. For the rest of the module SDK, see the [module development guide](./README.md).

Requirement: set `requires.core` in `module.json` to the core release that introduces editable mails (the one with core#1005).

## What to register, and what not

Register the mails the association would want to adapt: reminders, confirmations, welcome messages, the ones that end in «contact the association».

Never register:

- security mails (email verification, passwords, two-factor authentication, roles paused);
- mails to managers or moderators (new registration to review, reports, errors);
- mails whose main button carries a signed link or is what the mail is for: register them, if at all, with `mainButton: false`, so the button stays the module's.

Lines carrying data (dates, amounts, places, personal links) are never slots: they stay in the mail, written by the module, between the slots.

The information of each record (an event's, a table's, a tournament's «Información para los inscritos») is not a slot either: the module adds it right before the association's text with `ParticipantInformationMail::addTo()` (see [Information for participants](./participant-information.md)).

## Declaring a mail

Implement `App\Application\Mail\Content\Contracts\EditableMailInterface` and return the class from the service provider. The key starts with the module name and a dot (the rules of site block keys) and never changes, because it names the stored content:

```php
use App\Application\Mail\Content\Contracts\EditableMailInterface;

public function registerEditableMails(): array
{
    return [MembershipExpiringEditableMail::class];
}
```

```php
use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\EditableMailSlotsDTO;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;

final readonly class MembershipExpiringEditableMail implements EditableMailInterface
{
    public const string KEY = 'my-module.membership_expiring';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('my-module::mail.editable.expiring.label');
    }

    public function description(): string
    {
        return __('my-module::mail.editable.expiring.description');
    }

    public function placeholders(): array
    {
        return [
            new MailPlaceholderDTO('name', __('my-module::mail.editable.placeholders.name')),
            new MailPlaceholderDTO('date', __('my-module::mail.editable.placeholders.date')),
            new MailPlaceholderDTO('renew_url', __('my-module::mail.editable.placeholders.renew_url'), isLink: true),
        ];
    }

    public function slots(): EditableMailSlotsDTO
    {
        return new EditableMailSlotsDTO(subject: true, body: true, signOff: true, mainButton: true, extraButtons: true);
    }

    public function defaultSubject(): string
    {
        return __('my-module::mail.expiring.subject', ['date' => '{{date}}']);
    }

    public function defaultBody(): string
    {
        // The general lines the association's block replaces, as editor HTML
        return '<p>'.e(__('my-module::mail.expiring.contact')).'</p>';
    }

    public function defaultSignOff(): string
    {
        return '';
    }

    public function defaultMainButton(): ?MailButton
    {
        return new MailButton(__('my-module::mail.expiring.action'), '{{renew_url}}');
    }

    public function variants(): array
    {
        return ['account' => __('my-module::mail.editable.variants.account'), 'address' => __('my-module::mail.editable.variants.address')];
    }

    public function preview(?MailContentDocument $document, ?string $variant): MailMessage
    {
        return MembershipExpiringNotification::preview(sampleMember: $variant === 'address', document: $document)
            ->toMail(new AnonymousNotifiable);
    }
}
```

The registry keeps the class, never an instance; each request or job builds its own, so keep no state. It leaves out, with a warning once a day, a class that cannot be built, a key that is invalid or not the module's, an invalid or repeated placeholder, two classes with one key (both), and a mail offering its main button without a `defaultMainButton()`.

### Placeholders

- A name is `[a-z][a-z0-9_]*`, at most 40 characters. People write it `{{name}}` in the subject, the sign-off and a button's target, and insert it as a merge tag in the block (`<span data-type="mergeTag" data-id="name"></span>` in `defaultBody()`).
- Button labels take no placeholders: Laravel repeats the main button's label, unescaped and as Markdown, in the «can't click the button» line, so only the panel's own text may go there. A label with a marker is refused when saving and its button is left out when sending.
- A link placeholder (`isLink: true`) may be a button's target and must always have a value: give a fallback when some variant has none.
- Mark `mayBeEmpty: true` on a placeholder that is empty in some variant (a name for an address without account); the panel says so.
- Values are always text: the core escapes them for HTML and keeps them literal in the plain text part. Never pass HTML or Markdown.

### Variants

One editable mail is what a person recognises as one mail, even when the class has variants (an account or only an address, named or anonymous). One customization applies to all of them, a custom main button included. `variants()` names them for the preview, which draws every one.

## Building the mail

The mail asks for its content in `toMail()` (in the queue worker) and applies it slot by slot with `App\Notifications\Support\EditableMailMessage`, in its own order. Each closure writes what the mail always wrote; it runs only when the association changed nothing there:

```php
use App\Application\Mail\Content\Services\EditableMailContentInterface;
use App\Notifications\Support\EditableMailMessage;
use App\Notifications\Support\LiteralMailLine;

public function toMail(object $notifiable): MailMessage
{
    $content = app(EditableMailContentInterface::class)->for(MembershipExpiringEditableMail::KEY, [
        'name' => $this->memberName,
        'date' => $this->expiresOn,
        'renew_url' => route('my-module.renew'),
    ]);

    $mail = EditableMailMessage::subject(new MailMessage, $content, __('my-module::mail.expiring.subject', ['date' => $this->expiresOn]));
    // The member's name and the reason were written by people: text, never Markdown (see below)
    LiteralMailLine::greeting($mail, 'my-module::mail.greeting', ['name' => $this->memberName])
        ->line(__('my-module::mail.expiring.line', ['days' => $this->days])) // data: never a slot
        ->line(LiteralMailLine::labelled(__('my-module::mail.expiring.reason'), $this->reason));

    EditableMailMessage::body($mail, $content, fn (MailMessage $mail): MailMessage => $mail
        ->line(__('my-module::mail.expiring.contact')));
    EditableMailMessage::action($mail, $content, __('my-module::mail.expiring.action'), route('my-module.renew'));
    EditableMailMessage::extraButtons($mail, $content);

    return EditableMailMessage::signOff($mail, $content, fn (MailMessage $mail): MailMessage => $mail);
}
```

- `for()` never throws: anything unreadable or failing gives the original content, so the mail always goes out.
- A slot that names a placeholder the mail no longer declares goes back to the module's text; the panel then asks the association to review it.
- An empty block or sign-off removes the module's lines on purpose.
- For the preview, build the notification with the unsaved document and resolve it with `EditableMailContentInterface::resolve($key, $document, $values)` (null document: the original text), never by reading or writing the stored content.

## Values written by people in the fixed lines

Requirement: set `requires.core` in `module.json` to the core release that introduces `LiteralMailLine` (the one with core#1014). On an older core the class does not exist and the mail fails with a fatal error. This applies to every mail of a module, editable or not.

The fixed lines of a mail (the data lines and any line that is not a slot) are Markdown. A value a person wrote, an account's name, a title, a place, a reason, a note, must never format the mail or open a link: `[aquí](https://…)`, `![](…)`, `*` or `#` in a name would. Blade's `{{ }}` already encodes `& " ' < >`, so no tag or `<…>` autolink can form, but Markdown punctuation goes through.

`EscapesMarkdown::escape()` alone is not enough: Laravel writes the plain text part from the same Markdown without converting it, so the backslashes show there (`Sala 1\.2`, `Ana\-María`). Build those lines with `App\Notifications\Support\LiteralMailLine` instead (core#1014): the values are escaped in the HTML part and written as they are in the plain text part.

| Form | For |
|---|---|
| `LiteralMailLine::labelled($label, $value, $after = '')` | A data line, `**Lugar:** Sala 1.2`. Only `$value` is escaped: the label and `$after` are the module's own Markdown and go as they are, so never put a value a person wrote in them |
| `LiteralMailLine::translated($key, $values)` | A translated line whose replacements were all written by people |
| `LiteralMailLine::greeting($mail, $key, $values)` | The greeting (returns the `MailMessage`) |
| `LiteralMailLine::of(fn (Closure $literal): string => …)` | Any other line: a plural (`trans_choice`), a link of the site's own, a fixed replacement next to written ones. The closure writes the line passing each value a person wrote through `$literal`. Anything concatenated or replaced without `$literal` is raw Markdown. The closure runs twice (once per part), so it must be pure: read what it needs before, no queries, no side effects |

```php
use App\Notifications\Support\LiteralMailLine;
use Closure;

// $after is the module's own text (never escaped): here a translation with a number
$mail->line(LiteralMailLine::labelled(__('my-module::mail.place'), $booking->spaceName, ' '.__('my-module::mail.floor', ['floor' => $booking->floorNumber])))
    ->line(LiteralMailLine::translated('my-module::mail.reason', ['reason' => $booking->reason]))
    ->line(LiteralMailLine::of(fn (Closure $literal): string => trans_choice('my-module::mail.seats', $seats, [
        'count' => $seats, // the module's own value: as it is
        'table' => $literal($table->title),
    ])));
```

- Pass each value as it was written, never already escaped: escaping it again shows the backslashes in both parts.
- The line is normalised as `MailMessage::line()` normalises a string (line breaks joined by a space, ends trimmed), which Laravel does not do for an `Htmlable`. A greeting is a heading: line breaks in its values become spaces.
- When the values carry no Markdown punctuation the result is a plain string, and the mail is the same, byte for byte, in both parts, as one written with the values as they are. Otherwise it is an `Htmlable`. Read as a string, or as JSON in `MailMessage::toArray()`, it is its Markdown (the line written with `EscapesMarkdown`), so tests that read `introLines` keep working. Never call `toHtml()` to read it: it answers for the mail's render in progress, and outside one it gives the part of the last render (after a plain text render, the text). To check what a person reads, render the parts: `$mail->render()` for HTML and `app(Markdown::class)->renderText($mail->markdown, $mail->data())` for plain text.
- Only `greeting()` hands Laravel an `Htmlable` as the greeting (`SimpleMessage::greeting()` documents a string; the template prints it with `{{ }}`, which takes one): never pass a `LiteralMailLine` to `greeting()` yourself.
- Never build these lines on `MailPart` or `MailContentBlock`: they are the core's internals for editable slots, not a contract.

## When the module changes its text

Every stored customization keeps a fingerprint of the defaults and placeholder names it was saved against. Changing a default text or removing a placeholder marks the customized mail «Revisar» in the panel, with the new original shown; the association's text is still sent. A slot left as the default is stored as «original», so it follows the module's changes.

## Testing

- Register a test double of `EditableMailInterface` (see `Tests\Support\Mail\Content\FakeEditableMail` in the core) or the module's own class, and store content with `MailContentStoreInterface::save()`.
- Check the mail without customization renders as before, a customized subject and block replace the general lines, the lines with data stay, and values with `<b>` or `*` stay literal.
- Check a value with Markdown (`[x](https://…)`, `*`, `_`) is text in both parts: no link or emphasis in the HTML, no backslash in the plain text.
