# Legal pages

The four legal pages (privacy policy, legal notice, cookie policy, terms and conditions) are written in *Sitio web → Páginas legales*. Each page keeps its text and its switch in the `settings` table (`legal_<page>_content`, `legal_<page>_published`).

## History of versions (core#1286)

Every time a text is saved with changes, a version is written to `legal_page_versions` in the same transaction that writes the text: when the version cannot be written, the text is not saved either (`LegalHistoryNotWritableException`, the panel says nothing was saved).

- **What a version keeps**: the page, the text as written (with its labels), the text as the page showed it when it was saved (labels filled in, HTML cleaned: `LegalPageServiceInterface::render()`), whether the page was published, the account id that saved it and the moment. It can be proved later what a page said on a date. Later changes of the retention periods have their own history in *Privacidad*.
- **What is not a change**: saving the same text again (line endings and surrounding spaces do not count) or switching the page on or off alone. No version is written.
- **The text from before the history**: the first time a page changes and it has no versions, the text it had is kept first with the reason `before_history` and nobody's name. No data migration is needed.
- **Who**: `changed_by` is an account id and nothing else, with no foreign key, so anonymizing the account leaves an id that names nobody. The source `core.legal-page-versions` exports which pages the account saved and when, never the text, and answers Anonymized when erasing.
- **Impersonation**: refused in any mode, as the rest of the changes (`LegalPageVersionsInterface::recordChange()` checks `ImpersonationContextInterface`).
- **Never deleted by the application**.

Code that saves a legal text goes through `LegalPageVersionsInterface::recordChange()` inside its transaction, never around it.
