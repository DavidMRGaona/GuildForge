# Privacy policy pieces

What a module says in the privacy policy about the personal data it keeps (core#1278). The text travels with the module's version, so what the policy says and what the module does change together. The core composes the policy with the pieces of the modules a site has and fills what several modules share, and keeps a copy of what each module said for when its code is not there to say it (later issues: the assembled and own-text modes and the notice in the panel). A module of somebody else offers its pieces the same way.

The assembled policy only holds what the site has: there is no "if the site has…" in it, and the core does not list what a site could have.

## What a module offers

Return classes from `ModuleServiceProvider::registerPrivacyPolicyPieces()`. Each implements `App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface`. Extend `AbstractPrivacyPolicyPieces` and override only what the module has. A module may return several classes. Classes are built in each request or job that reads them, hold no state and never read settings, the database, the signed-in user, the session or the request: what they say is the same for everybody. Give them no constructor dependencies: the core also asks a module that is turned off, whose provider is built but neither registered nor booted, so none of its bindings, translations or settings are there.

A module that keeps nothing about people says so with `keepsNoPersonalData()` and offers none. Both at once is a contradiction: the module is unreadable. So is saying it and offering [personal data sources](./personal-data.md), since they say it does keep something (core#1322). A running module that offers none and does not say it keeps nothing is named as undeclared: its part of the policy has to be described by hand.

## What is particular and what is shared

A **use** (`uses()`) is what only the module does: its own block of section 5. The blocks several modules share belong to the core, which has the text and the gaps: registrations and bookings, repeated registrations, who manages what, browsing and measurement. The module puts a short phrase in each gap (`listItems()`), and what is particular in its own use. «Tournament results» is a use of tournaments. «You can sign up for a tournament» is the phrase `torneos` in the slot `Places`.

## The slots

Everything the policy says of a module fits in these, and nothing else is offered.

| Method | Section | Holds | Example |
|---|---|---|---|
| `uses()` → `PolicyUseDTO` | 5 | A block: `key` (`<module>.<thing>`), `title`, `data` («Datos y finalidad»), `legalBasis` (the text with the article), `legalBases` (the `PersonalDataLegalBasis` it relies on), `mandatory`, `retention`, `order` | «Mesas de juego y campañas» |
| `categories()` → `PolicyCategoryDTO` | 6 | A line with its own label | «Datos de socios: Número de socio, fecha de nacimiento…» |
| `retention()` → `PolicyLineDTO` | 7 | An item that starts with its label in bold | `<strong>Contactos de otras organizaciones:</strong> Mientras la organización esté activa…` |
| `recipients()` → `PolicyLineDTO` | 8 | An item that starts with who receives the data | «Las plataformas de anuncios (Telegram…), que reciben lo que se anuncia…» |
| `transfers()` → `PolicyLineDTO` | 9 | A paragraph about services with a policy of their own that may treat data outside the EEA | «Los servicios de contenido incrustado en el foro también pueden tratar datos fuera del Espacio Económico Europeo…» |
| `leaving()` → `PolicyLineDTO` | 10 | A sentence about what happens when somebody leaves, understood alone | «Sale de las campañas que no han terminado…» |
| `listItems()` → `PolicyListItemDTO` | any | One phrase for a gap of the core | see below |

`listItems()` slots (`PolicyListSlot`), each a gap in a sentence of the core. The phrase is plain text on one line, lower case, no full stop, in the form the slot asks for. Where a slot has a common phrase (`commonPhrase()`), modules that mean the same thing use exactly it, so it is said once.

| Slot | Reads in | Phrases | Common phrase |
|---|---|---|---|
| `Places` | registrations: «su plaza en …» and «se cancelan sus plazas en …» | `eventos`, `mesas`, `torneos` | |
| `Bookings` | registrations: what can be booked | `sus reservas` | `sus reservas` |
| `Participation` | categories: «Datos de participación: …» | `inscripciones`, `mesas`, `reservas` | `inscripciones` |
| `GuestOrigins` | retention: guests, «quienes … sin tener cuenta» | `se inscriben en una actividad`, `responden a una encuesta` | `se inscriben en una actividad` |
| `ManagedThings` | who manages what: «quién creó o cambió …» | `los contactos`, `las encuestas` | |
| `Written` | categories: «Lo que usted escribe: …» | `publicaciones`, `respuestas a encuestas` | |
| `OwnRecords` | retention: «Datos de … de quien tiene cuenta» | `inscripciones`, `respuestas a encuestas` | `inscripciones` |
| `Notes` | the category «Anotaciones de la asociación: notas internas sobre …», always in the plural | `sus inscripciones`, `sus reservas`, `su ficha de socio` | `sus inscripciones` |
| `MandatoryNotices` | what is obligatory: the notices that cannot be turned off | `inscripciones`, `cuotas`, `suspensiones del foro` | `inscripciones` |
| `Processors` | recipients: providers that work for the site | `envío del boletín` | |
| `OutsideEeaProviders` | transfers: providers on the association's contract that may treat data outside the EEA | `envío del boletín` | |
| `DuplicateGuardEnds` | repeated registrations: when the fingerprint is deleted | `empieza el torneo`, `termina la mesa` | |
| `NavigationData` | categories: browsing | `su elección sobre las cookies` | |
| `Announced` | the gap `{{anunciado}}` in the data of a use | `abre una encuesta general`, `se crea un tema del foro en una categoría que ella elija` | |

The policy is written in Spanish only, so every module writes its phrases in Spanish and uses the common phrase of the slot when it has one, so a phrase said by several modules is said once.

The core joins the phrases of a slot (`PolicyEnumeration::join()`): «a», «a y b», «a, b y c», a phrase said twice once, and in Spanish «e» / «u» before an «i» or «o» sound («encuestas e inscripciones», «mesas u hogares»). Alternatives join with «o». A sentence with no phrase left is left out whole, and a shared block appears when one of its slots has a phrase.

`Announced` is read through a gap in the data of a use (and in no other text): write `{{anunciado}}` where the list goes («…puede enviar un anuncio cuando {{anunciado}}.»). The core puts there what it announces itself followed by the phrases of the modules, joined with «o», never empty.

`coveredBases()` of a slot is what the block of the core where it is read already explains (`Places` and `Bookings`: a contract, `ManagedThings` and `DuplicateGuardEnds`: a legitimate interest). A module whose personal data is only that has no use to explain it, and the test of the bases counts it. Take care: `ManagedThings` covers every legitimate interest of the module, so it can hide a use that was forgotten. Say what is particular (the address that notifies the organizer, for instance) in a use of its own, and do not widen `coveredBases()`.

## How to write

- The core orders the modules (by name) and numbers the sections. `order` is only among the pieces of the same module: leave the default unless the module needs one before another.
- Every field of a use, every line and every category text starts with a capital and ends with a full stop. Retention lines start with the label in bold. Phrases are lower case with no full stop and no semicolon.
- Never write the number of a section («apartado 7», «sección 7», «section 7»): use `{{apartado_plazos}}` for the one on retention. Citing the law is fine («el apartado 1 del artículo 6 del RGPD»).
- The fields read after their label (`Datos y finalidad:`). Write whole sentences.
- Lines of section 8 start with who receives the data. Lines of section 10 are understood alone, because the core puts them among others.
- A fixed period of the module (90 days, 12 months) is written in the text and the test checks the figure against the module's own constant.
- Texts are stored with the retention labels unresolved (`{{plazo_socios}}`, see [retention periods](./retention-policy.md)). They are filled in when the page is shown.
- Texts are written in Spanish, in the module's own class: not in its `lang/` files, not with `__()`. The policy is assembled in Spanish only, whatever the language of the request or of the job that reads it (the reader reads in Spanish), and who needs another language writes their own text (core#1286). A piece never depends on settings, the database, the user or the request.

## What is checked

`PrivacyPolicyPiecesReaderInterface::read()` (scoped, always reads in Spanish, never throws) builds each class, checks it and returns what is read plus what cannot be trusted. **A single invalid part makes the whole module unreadable**: a module with a part missing would keep a treatment quiet. It contributes nothing and the set is not complete (`PolicyPiecesSetDTO::isComplete()`), so nobody composes it as if it were. `problems` says by module which class failed and why, and each one is warned once a day (`privacy_pieces:warned:`) with module, class and reason, an exception only by its class. Enabled modules that did not load (`broken`), modules that are not running (`inactive`) and failing to read the installed modules also leave the set incomplete or named, as in the personal data reader.

Reasons: `contract` (not a `PrivacyPolicyPiecesInterface`), `build` (cannot be built or throws), `invalid` (a DTO refused a text), `shape` (a list holds something else), `owner` (a use key that is not `<module>.<thing>` of this module), `duplicate` (a repeated use key), `too_many`, `empty` (a class with nothing in it, core#1312: one forgotten among others counts too), `retention_label`, `contradiction` (pieces, and `keepsNoPersonalData()`), `sources_contradiction` (personal data sources, and `keepsNoPersonalData()`), `owner_conflict`, `hook`.

Texts (`PolicyText`): one line of valid UTF-8, no control, zero-width or direction characters, no HTML entity (write the character: `D&D`), no section named by its number, not a translation key nobody translated. Phrases, titles and labels are plain text (120, 80 and 60 characters). The other texts allow inline `<strong>`, `<em>` and `<a href>` properly closed and nested, with an address that `LinkTargetRule` accepts (https or a path of the site) and no gap inside it, plus the gaps of the core (the retention labels, `{{apartado_plazos}}` and `{{anunciado}}`). Limits: a use field 1500 characters, a line 800, a category 400, at most 12 uses, 8 categories, 12 lines of each list and 10 phrases per slot and module. The text that is kept is the text trimmed.

## Testing a module

```php
use Tests\Support\Legal\PrivacyPolicyPiecesTestCase;

final class PrivacyPolicyPiecesTest extends PrivacyPolicyPiecesTestCase
{
    protected ?string $moduleName = 'game-tables';

    public function test_the_periods_are_the_ones_the_code_uses(): void
    {
        $this->assertPolicyPiecesStatePeriod(DeleteOldChanges::MONTHS, 'meses');
    }
}
```

`PrivacyPolicyPiecesContractTests` (used by the test case) checks that the module's pieces are read (and, if not, says which class failed and why), that the texts do not follow the language of the request (they are read in Spanish), that every slot joins well with one, two and three phrases, and that the legal bases of the module's personal data sources and of its uses (plus those the slots cover) agree both ways: a message says which source or use is missing a basis and where. A test with another base class uses the trait directly and implements `privacyPolicyPiecesOwner()`.

The core's reserves (see below) are modules written against the contract with what the policy said before the modules had a say (game-tables, forum, contacts, memberships, cookie-consent, channel-notifications, tournaments, event-registrations, venue-bookings, surveys, newsletter, inventory, achievements, transparency, announcements): copy the nearest one.

## How the policy is put together (core#1285)

`PrivacyPolicyAssemblerInterface::assemble()` (scoped, never throws) returns a `PolicyAssemblyDTO`: the text, and apart from it what is missing and why. It saves nothing. It runs the code of every module, so nothing in a web request asks it: the panel goes through `SharedPolicyAssemblyInterface`, which runs, one at a time for the whole site, `privacy-policy:assemble` in a process of its own, and the page shows the last one applied (core#1286, see [legal pages](../legal-pages.md#the-privacy-policy-assembled-or-own-text-core1286)). `PolicyAssemblyDTO::$moduleTexts` says, for each module with something to say, whose text it is (`own`, `kept` or `reserve`), of which version, and a fingerprint of its words. With them the panel tells what changed since the policy was applied ([legal pages](../legal-pages.md#when-the-applied-policy-no-longer-fits-the-site-core1287)): changing the words of a piece is a notice on every site that uses the assembled policy, so do not reword one without need.

- **Order**: the core rules it (`PolicyModuleOrder`), with the order of the policy reviewed in core#1061: each module's blocks of section 5 come after the block of the core named in `SECTION_FIVE`, and the lines of the other sections and the phrases of the slots follow the same order. A module the core does not know goes last in each section, by name. Each module's own uses, categories and lines go by their `order`. The same modules always give the same text. A phrase said by several modules is said once, and a retention line said by two modules in the same words too.
- **Usage statistics** (core#1306): the core's own section "Estadísticas de uso" goes before "Modificaciones" and is written only if the site measures its use (`AnalyticsConfigurationInterface::enabled()`, through `UsageMeasurementDTO`), so the numbering of the last sections shifts by one with it. Its lines about replays, browser errors and the panel appear only if each is on. The data of the tool (name, hosting, provider, transfer, months kept) are not in the assembled text: they are labels (`{{estadisticas_*}}`, see `docs/analytics.md`) resolved when the page is shown. When the measurement cannot be read, the section is written and `PolicyAssemblyDTO::$measurementRead` is false, so `isComplete()` is too. Modules never write about the analytics tool.
- **Gaps of the core** (`{{apartado_plazos}}` and `{{anunciado}}`) are filled by the assembly. The retention labels (`{{plazo_*}}`) and the data of the association (`{{nombre}}`…) stay as they are for when the page is shown.
- **Shared blocks** appear when a module has something to put in them, so no title names what the site lacks: «Inscripciones y reservas» becomes «Inscripciones» or «Reservas», «Prevención de inscripciones repetidas» needs a phrase in `DuplicateGuardEnds`. What the core keeps about private messages is the block «Mensajes privados» and, for reports and withdrawals, «Convivencia y moderación»: neither names the forum. A module that moderates something of its own (the forum) says it in a use of its own.
- **Whose text it is**, per module that may keep data about people, in this order: its own pieces, when it declares them and they can be read; the copy kept of what it said ([below](#when-the-module-is-not-there-to-say-it-core1288)); the core's reserve (`PolicyReserves`); nobody's, and then the module is named in `gaps` with the reason `no_text`. The answer says which: `ownTextModules`, `keptTextModules` (module => the version that said it) and `reserveModules`.
- **What leaves it incomplete**: a module that is unreadable (`unreadable`) or did not load (`not_loaded`) is always listed, with `keptTextUsed` or `reserveUsed` when something stands in for it. So is one whose copy cannot be read (`kept_text_unreadable`), even with a reserve, which may say less than the copy did, and one whose copy is not about the data that is there (`kept_text_outdated`, below). A module installed but off, or uninstalled leaving data, with a good copy or a reserve leaves no gap. `isComplete()` is false while there is any gap, and when the installed modules could not be read.
- **Language**: the policy is assembled in Spanish only, whatever the language of the site or of the job, and the answer says so (`PolicyAssemblyDTO::$language`, `es`), so the page that shows it can say `lang="es"`. Who needs another language writes their own text (core#1286).
- A module that keeps nothing about people (`keepsNoPersonalData()`) is not in the text and needs no reserve.

### When the module is not there to say it (core#1288)

The code of a module that is off is not loaded, and that of an uninstalled one is gone, but its data may still be in the database. So the core keeps, in `kept_policy_pieces`, the last thing each module said that could be trusted and **the version of the module that said it**. A module does nothing for this besides declaring its pieces.

- **When it is kept**: when the module is turned on or updated, when it is uninstalled (before anything is touched) and in a daily review of every installed module (`privacy-policy:keep-pieces`), which also gives existing sites their copies once their modules declare pieces: until then there is nothing to keep, and the reserves go on standing in. When `module:discover` finds a new version of an installed module, because a deployment replaced its files, it is kept then too. The review asks the modules that are off too, while their files are there and are compatible. A module put on the site but never turned on has no data, so nothing is kept of it.
- **Always in a process of its own**, one per module (`privacy-policy:keep-pieces <module>`), the daily review included. The process that replaced the files still has the old classes, and would keep the old text as the new version's. And a class that does not fit the contract (a method with another signature) ends the process with an error nobody can catch: this way it never undoes an update already finished, stops an uninstall or leaves the other modules without their copy. Nothing is kept while the files and the database say different versions (`changing`): an update is halfway, or `module:discover` has not run since the files changed.
- **What never replaces a good copy**: pieces that are refused for any reason, a hook that throws, a module that stopped offering pieces without saying it keeps nothing (`undeclared`), classes with nothing in them (`empty`) and code that is missing or not compatible (`no_code`). Run with a module, the command says what came of it and why, and what is wrong with a text, or that a module that did declare pieces no longer does, is warned once a day (`kept_policy_pieces:warned:`), never with the text.
- **When it is outdated**: the copy still stands in, but the policy is not complete and says `kept_text_outdated`, because what the module does may no longer be what the copy says. That is a module that runs and stopped declaring pieces, and one that is off or uninstalled at a version other than the one of its copy: a version that broke what it says and ran all the same. An incompatible version is neither loaded nor migrated, so the data is that of the last version that ran, noted next to the copy (`ran_version`, core#1319) before its pieces are asked: a version put on the site that never ran does not make the copy outdated, and one that ran with its text broken goes on doing so once the core moves on without it. For uninstalled modules the version whose data stayed is in `uninstalled_modules`, and one uninstalled before it was noted counts as outdated. Installing a version that declares its pieces well, and turning it on, puts it right.
- **When it goes**: when the module says it keeps nothing about people, and when it is uninstalled unless it is noted in `uninstalled_modules`. The copy lasts exactly as long as that note ([personal data](./personal-data.md#failing-closed)), so deleting the data deletes the text. An uninstall is refused, with nothing touched, when the copies cannot be read.
- **Never trusted when read**: a copy goes through the same checks as the pieces a module offers (`PiecesBuilder`), because it comes from the database and is drawn as HTML. One that breaks a rule is not used and the policy says it is not complete. The next good answer of the module replaces it.
- **Earlier copies have to go on being readable.** Nobody can ask an uninstalled module again, so a copy that stops being readable is lost. A new format (`StoredPieces`) goes on reading the earlier ones. Making a rule of the contract stricter, or taking away a slot of `PolicyListSlot`, a legal basis or a gap, applies to the copies too: let what was already kept through, or turn it into what the new rule asks for when it is read.

Consumers read the copies only through the assembly. `KeptPolicyPiecesInterface` is written only by the review and the module manager.

### Reserves

`App\Infrastructure\Legal\Reserves\` holds one class per module that had text in the policy, written against the contract, and `PolicyReserves` maps the module to its class in one line each. When a module publishes its pieces (`registerPrivacyPolicyPieces()`) its text wins at once, and from then on so does the copy kept of it.

**A reserve can be deleted when both are true:**

1. The core requires the version of the module that brings its pieces, so no site runs an older one that says nothing.
2. No site can have the module off or uninstalled with its data **and no copy**. That is a site that turned it off or uninstalled it before that version, and nothing ever fills in its copy. Check it on each site you know in the panel, under "De dónde sale el texto de cada módulo" of the privacy policy, or with `reserveModules` of the assembly: the module must not be there.

Where the second cannot be known (a site of somebody else), deleting the reserve hides nothing: the policy names the module as without text and is not complete, and whoever runs the site has to install and turn on the module once, or delete its data. Keep the reserve if that is too much to ask.

Then delete its line and its class, and point at another reserve the tests that read it as an example of valid pieces (`PrivacyPolicyPiecesReaderTest`, `PrivacyPolicyPiecesContractTraitTest` and `PrivacyPolicyPiecesEventRegistrationsTest` use the reserves of contacts, forum, game-tables and event-registrations, and `KeptPolicyPiecesTest` the one of contacts). `PrivacyPolicyAssemblerReviewedTextTest` lists, each with its reason, how the text with every module differs from the one reviewed in core#1061, and fails on a sentence that changes without being listed.
