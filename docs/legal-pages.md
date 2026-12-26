# Legal pages

The four legal pages (privacy policy, legal notice, cookie policy, terms and conditions) are written in *Sitio web → Páginas legales*. Each page keeps its text and its switch in the `settings` table (`legal_<page>_content`, `legal_<page>_published`). `LegalTextRendererInterface::render()` is the one place that turns a text into what the page shows (labels filled in, HTML cleaned); `LegalPageService` is both the reader of the public page and that renderer.

## History of versions (core#1286)

The history exists to prove what a page said on a date. A version is written to `legal_page_versions` whenever **what the page shows, or whether it is published, is not what the last version says**. That covers a new text, a change of the data of the association the text fills in, and the switch. Each version keeps the text as written, the text as the page showed it, whether it was published, the account id that saved it (an id only, never a name) and the moment.

- **Same transaction**: a save writes the texts and their versions together, with the rows of the four texts locked and read from the table. When a version cannot be written, nothing is saved (`LegalHistoryNotWritableException`, the panel says so). While impersonating, in any mode, the save is refused and the panel says why.
- **Two people at once**: the page remembers the four texts it opened with. If another save changed them meanwhile, this one is refused with a notice, so an older form never undoes a newer text.
- **What is not a change**: the way the editor writes the same text (line endings, spaces between tags, empty paragraphs) is not. A text the form carries only re-written by the editor stays as it was stored, so saving another field never rewrites it nor makes a version in anybody's name.
- **Changes nobody saved**: the daily command `legal-pages:review-versions` compares what each page shows today with its last version and keeps a new one, with no author and the reason `reviewed`, when it changed by another way (a retention period, the analytics tool, a module, a command that moves images or converts content). A page with no version gets its text as the first one (`before_history`, no author). Without changes it writes nothing.
- **The text from before the history**: the first time a save changes a page with no versions, the text it had is kept first, as it was shown before that save, with nobody's name. No data migration is needed.
- **`fingerprint`**: a hash of what the page showed and whether it was published, normalised as in `LegalTextFingerprint`. The review compares it, so it never loads the texts. It is not recalculated when a version is edited afterwards, so covering a datum of an old version does not create versions.
- **Who**: `changed_by` is an account id and nothing else, with no foreign key, so anonymizing the account leaves an id that names nobody. The source `core.legal-page-versions` exports which pages the account saved and when, never the text, and answers Anonymized when erasing. The privacy policy says it where it lists what keeps who changed each thing.
- **Personal data inside the texts**: a version keeps the text as it was published, with whatever it named (an address, an email). They stay on purpose, to be able to prove what was published. `redacted_at` and `redacted_by` are there so a datum can be covered later in one version: when, and by which account, never what it said.
- **Old images**: the media library counts the images of old versions as used (`legal_versions` usages), and `content:move-editor-images-to-cloudinary` reads them as texts that name local files, keeps those copies and never rewrites a version (`ReadsEditorTextsOnly`).
- **Never deleted by the application**.

Code that saves a legal text goes through `LegalPageVersionsInterface::recordChange()` inside its transaction, never around it, passing the page as it was shown before anything was written.
