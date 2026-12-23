# Announced content

A module that announces something (a general survey, a forum discussion) dispatches a core event with the text and the link ready to post. Whoever posts it does it from a queue, some time later. Meanwhile the survey may have been closed or the discussion hidden, and nobody should read an announcement whose link leads nowhere. This contract lets the module that announced it say, right before each send, whether it can still go out, without either module knowing the other. For the rest of the module SDK, see the [module development guide](./README.md).

| Contract | Hook | What it gives |
|----------|------|---------------|
| `AnnouncedContentSourceInterface` | `registerAnnouncedContentSources()` | Whether something the module announced can still be announced |
| `AnnouncedContentInterface` (to use, not to implement) | — | The answer for a type and an id, failing closed |

The contracts live in `App\Application\AnnouncedContent\Contracts` and `…\Services`, the status in `App\Application\AnnouncedContent\Enums`. `requires.core` is mandatory for a module that offers or asks: set it to the core release with #1169 or later.

Events, articles and galleries are core models with their own flag (`is_published`): a sender looks at them directly.

## Announcing something

Two things, always together: a source, and its type in the event.

```php
public function registerAnnouncedContentSources(): array
{
    return [DiscussionAnnouncedContentSource::class];
}
```

```php
final readonly class DiscussionAnnouncedContentSource implements AnnouncedContentSourceInterface
{
    public const string TYPE = 'forum.discussion';

    public function type(): string
    {
        return self::TYPE;
    }

    public function isAnnounceable(string $id, string $url): bool
    {
        $discussion = Str::isUuid($id) ? $this->discussions->find(new DiscussionId($id)) : null;

        return $discussion instanceof Discussion && $this->rule->mayBeAnnounced($discussion);
    }
}
```

```php
event(new ForumDiscussionStarted(/* … */, sourceType: DiscussionAnnouncedContentSource::TYPE));
```

- `type()`: `<module>.<thing>`, in the format of site block keys. It starts with the module that registers it and travels in queued jobs, so it never changes.
- `isAnnounceable($id, $url)`: the id and the address are the ones the event carries. **Use the rule that decided to announce it**, not a copy of it, so both change together, and add what only matters afterwards (a closing date that has passed, a first post hidden with its text already in the excerpt).
- **The address may be dead though the thing is still there**: a survey whose public link was renewed after announcing it is open, and the old link refuses. When an address can stop working on its own, compare it with the one the thing has now, by its path and never by the whole address (the host comes from the request in one process and from the configuration in another). The whole path counts, a token in it included (`/encuestas/<survey>/abierta/<token>`): with another token it is another address, and the announcement does not go out. The query string and the fragment do not count, so never put there what makes the address valid. Ignore `$url` when old addresses keep leading to it.
- An id that no longer exists or could never be one is `false`, never an exception. PostgreSQL refuses an id that is not a UUID in a query: check it before.
- A failure is an exception, never `false`: `false` drops the announcement for good, an exception has it tried again.
- The answer is the same for everybody. It is asked from queued jobs: never read the signed-in user, the session or the request.

Never set `sourceType` without registering the source: with nobody to answer, nothing is ever sent.

## Sending announcements

Keep the event's `sourceType`, id and address in the queued job and ask right before each send, for each channel and attempt:

```php
$status = app(AnnouncedContentInterface::class)->statusOf($sourceType, $id, $url);

if ($status === AnnouncedContentStatus::Failed) {
    throw new RuntimeException('Whether it can still be announced could not be asked.');
}

return $status->mayGoOut();
```

`statusOf()` never throws:

| Status | When | What to do |
|---|---|---|
| `Announceable` | Its source says yes | Send it |
| `Withdrawn` | Its source says no | Drop it |
| `Missing` | Nobody answers for the type: its module is disabled, uninstalled or incompatible, its `module.json` is missing or cannot be read (the core refuses it as incompatible), or it runs and does not offer the type | Drop it |
| `Failed` | It could not be asked | Throw, so the queue tries again, after a wait. Once the attempts are over it is not sent |

`Failed` covers a source that throws, does not build, is not a source, has an invalid type or shares it with another one, a hook that threw, an enabled and compatible module that is not loaded (its provider threw or is missing), and modules that cannot be read. None of them is taken for `Missing`, since a passing failure would lose the announcement.

**Give the retries a wait.** Without a `backoff` the queue tries a failed job again at once, and a database that is away for a few seconds uses up every attempt. Set it in the notification or the job (`public array $backoff = [30, 120];`). A hook that threw while its module booted does not mend by itself: it stays `Failed` until the worker restarts, which the usual waits may not cover, and the job then ends among the failed ones, where it can be retried.

### Events without a type

An event without a `sourceType` comes from a module released before this contract. Nobody can be asked, so it goes out unchecked, as it did before, and so does a job queued by an earlier version of the sender. This way nobody loses announcements, whichever module is updated first. Read the property with `$event->sourceType ?? null`: in an event an earlier core serialized (a queued listener) it is uninitialised, and reading it directly throws.

**That is the only case that goes out unchecked, and it depends on the event alone.** Once an event carries a type, the answer is required: with nobody to give it (`Missing`), because the module was disabled after announcing or never registered its source, nothing is sent. Never take `Missing` for an old module, and never leave the type out of a new event to skip the check.

## Problems in the log

Each problem is logged once a day per source and reason, with the source class, its module, the reason and the exception class only, never its message nor the id asked. Reasons: `unbuildable`, `not_a_source`, `invalid_type`, `duplicate_type`, `threw`, `unreadable_hook`, `module_not_loaded`, `modules_unreadable` and `type_not_offered` (the module runs and announced something of a type it does not answer for, so all of it is dropped: register the source).

## Testing

The support is in `Tests\Support\AnnouncedContent`:

- **Modules that announce** extend `AnnouncedContentSourceTestCase` (a `ModuleTestCase` that enables the module) with `$moduleName`, and say how to build the source, something that can be announced, its address and how to withdraw it (`announcedContentSource()`, `createAnnounceableContent()`, `announcedContentUrl($id)`, `withdrawAnnounceableContent($id)`). The checks, in the trait `AnnouncedContentSourceContractTests`, make sure the core asks the source, that withdrawn, unknown and malformed ids do not go out, and that the answer is the same whoever is signed in. Run them on PostgreSQL too. `announcedContentStatus($id, $url)` asks as a queued job would (with its current address by default), for the module's own tests. What they cannot check: every way the content can stop being announceable, and that the event carries the type.
- **Modules that send** bind `FakeAnnouncedContent` as `AnnouncedContentInterface` and say each status with `set($type, $id, $status)`. Nobody answers for the rest (`Missing`), and `$asked` keeps what was asked.
- `FakeAnnouncedContentSource` is a source that announces the ids it holds or throws its `$failure`. Register it in `AnnouncedContentSourceRegistryInterface` to stand for another module's source with the real reader.
