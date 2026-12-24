# Privacy policy pieces

What a module says in the privacy policy about the personal data it keeps (core#1278). The text travels
with the module's version, so what the policy says and what the module does change together. The core
composes the policy with the pieces of the modules a site has (later issues: the fallback pieces of the
core, the assembled and own-text modes, and the notice in the panel). A module of somebody else offers its
pieces the same way.

## What a module offers

Return classes from `ModuleServiceProvider::registerPrivacyPolicyPieces()`. Each implements
`App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface`; extend `AbstractPrivacyPolicyPieces` and
override only what the module has. A module may return several classes (one per feature). Classes are built in
each request or job that reads them, hold no state and never read the signed-in user, the session or the
request.

A module that keeps nothing about people says so with `keepsNoPersonalData()` and offers none. Both at once is a
contradiction: the module is unreadable. A running module that offers none and does not say it keeps nothing is
named as undeclared: the policy has to be described by hand for it.

## The slots

Everything the template says today for a module fits in these, and nothing else is offered.

| Method | Section | Holds | Example |
|---|---|---|---|
| `uses()` → `PolicyUseDTO` | 5 | A block: `key` (`<module>.<thing>`), `title`, `data` («Datos y finalidad»), `legalBasis` (the text with the article), `legalBases` (the `PersonalDataLegalBasis` it relies on), `mandatory`, `retention`, `order` | «Mesas de juego y campañas» |
| `categories()` → `PolicyCategoryDTO` | 6 | A line with its own label | «Datos de contacto de otras organizaciones: cargo, correo…» |
| `retention()` → `PolicyLineDTO` | 7 | An item, retention labels allowed | «Contactos de otras organizaciones: … durante {{plazo_contactos}}…» |
| `recipients()` → `PolicyLineDTO` | 8 | An item | «Si dirige una mesa, cualquiera puede ver su nombre…» |
| `transfers()` → `PolicyLineDTO` | 9 | A paragraph | «Los servicios de contenido incrustado en el foro también pueden tratar datos fuera del EEE…» |
| `leaving()` → `PolicyLineDTO` | 10 | A sentence about what happens when somebody leaves | «También sale de las campañas que no han terminado…» |
| `listItems()` → `PolicyListItemDTO` | any | One phrase for a sentence of the core that lists what several modules do | see below |

`listItems()` slots (`PolicyListSlot`), each a gap in a sentence of the core. The phrase is plain text, lower case, in
the form the slot asks for:

| Slot | Reads in | Example phrase |
|---|---|---|
| `Features` | the introduction of the uses | `las mesas de juego`, `el boletín` |
| `Participation` | categories: data of participation | `mesas`, `torneos` |
| `GuestOrigins` | retention: guests | `se inscriben en una mesa`, `responden a una encuesta` |
| `ManagedThings` | «Quién gestiona cada cosa» | `los contactos`, `las encuestas` |
| `Written` | categories: what you write | `respuestas a encuestas` |
| `OwnRecords` | retention: records of somebody with an account | `inscripciones en mesas`, `reservas` |
| `Notes` | what the association may note about you | `sus inscripciones`, `su ficha de socio` |
| `Mandatory` | examples of what is obligatory | `suspensiones del foro`, `cuotas` |
| `SeatsCancelled` | when somebody leaves, places that are cancelled | `mesas`, `torneos` |
| `Processors` | providers that work for the site | `envío del boletín` |
| `Announced` | what is announced on other platforms | `se crea un tema del foro en una categoría que ella elija` |

The core joins the phrases of a slot (`PolicyEnumeration::join()`): «a», «a y b», «a, b y c» (`o` / `or` for
alternatives), ordered by `order` and then by text. A sentence with no phrase left is left out whole. Every slot is
used by at least one module: the tests that fix the contract fail when nobody does, so a slot nobody needs is taken out.

## What is checked

`PrivacyPolicyPiecesReaderInterface::read()` (scoped, never throws) builds each class, checks it and returns what is read plus the modules it cannot use. **A single invalid part makes the whole module unreadable**: a module with a part missing would keep a treatment quiet. It contributes nothing and the policy is not complete (`PolicyPiecesSetDTO::isComplete()`), so nobody composes it as if it were. Each is warned once a day (`privacy_pieces:warned:`) with module, class and reason, an exception only by its class.

Reasons: `contract` (not a `PrivacyPolicyPiecesInterface`), `build` (cannot be built or throws), `invalid` (a DTO refused a text), `shape` (a list holds something else), `owner` (a use key that is not `<module>.<thing>` of this module), `duplicate` (a repeated use key), `too_many`, `contradiction`, `owner_conflict`, `hook`.

Texts:

- Phrases of `listItems()` and titles and labels: plain text (no markup, no entities, no labels), at most 120 / 80 / 60 characters.
- Other texts: inline `<strong>`, `<em>` and `<a href>` to `https` or to a path of the site, plus the retention labels (`{{plazo_socios}}`, see [retention periods](./retention-policy.md)). Any other tag or attribute, `&`, control or direction characters, or a `{{` that is not a label refuses the text. Limits: a use field 1500 characters, a line 800, a category 400.
- At most 12 uses, 8 categories, 12 lines of each list and 10 phrases per slot and module.
- The texts are stored with the retention labels unresolved: they are filled in when the page is shown, as with the rest of the policy.
- A fixed period of the module (90 days, 12 months) is written in the text. The tests check the figure against the module's own constant (see below).
- Texts are in the language of the application, from the module's own `lang/` (`es` and `en`), with `__()`.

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

`PrivacyPolicyPiecesContractTests` (used by the test case) checks that the module's pieces are read, that every text is translated into `es` and `en`, that every slot joins well with one, two and three phrases, and that the legal bases of the module's personal data sources and of its uses agree both ways: a message says which source or use is missing a basis and where. A test with another base class uses the trait directly and implements `privacyPolicyPiecesOwner()`.

`Tests\Support\Legal\Pieces\` holds three modules written against the contract with what the template says today (game-tables, forum, contacts), and two that only list themselves (surveys, newsletter): copy the nearest one.
