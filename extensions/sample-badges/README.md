# Sample Badges Extension (`qa-cms/sample-badges`)

Reference extension for Q&A CMS demonstrating:

- **Route:** `GET /badges` (`sample-badges.index`) via `BadgeController`
- **Lazy PSR-14 Listener:** `AnswerAcceptedBadgeListener` on `QuestionAnswer\Contracts\Events\AnswerAccepted`
- **Template Slot & Admin Nav:** `question.sidebar.badges` slot and `/admin/extensions/sample-badges` nav entry
- **Namespaced Migration:** `CreateSampleBadgesTable` (reversible, rolled back on uninstall via `migrations.rollback_on_uninstall`)
- **Translated Strings:** `lang/en/badges.php` resolved via `BadgeCatalog`

See [extensions/SDK.md](../SDK.md) for the full Extension SDK guide.
