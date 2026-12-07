# Changelog

All notable changes to this project are listed here. The project uses [semantic versioning](https://semver.org).

## [1.0.2] - 2026-12-07

### Added

- The release ZIP holds its version in `composer.json`, so a Composer site can install it from an artifact folder, as with the DigitalTolk TYPO3 extension. The installation manual describes it.

## [1.0.1] - 2026-12-07

### Fixed

- The provider that Drupal adds when the module is turned on can get its first adapter URL in the form, also when the token and the connection key come from `settings.php` or the environment. Before, the form refused the URL.
- The manuals tell you to edit the provider that Drupal adds, instead of adding a new one with the same name.

## [1.0.0] - 2026-12-07

### Added

- A client for the DigitalTolk CMS API: ping, packages, uploads, status, downloads, imported and cancel.
- The DigitalTolk translator for TMGMT, with a settings form that shows the connection and its languages.
- A checkout sends one order to DigitalTolk for all target languages that share the source language and the items, with an optional due date and note. The due time is 17:00 on the chosen day in the user's timezone. The form refuses a day in the past.
- A cancel in TMGMT cancels the whole DigitalTolk order. If DigitalTolk works on the order already, the jobs stay active. If DigitalTolk has no such order, the jobs are aborted.
- A failed ping is remembered for one minute, so pages do not wait for an adapter that is down.
- Translations come back into TMGMT. Cron checks open orders, and orders finished in the last 30 days, every 15 minutes or at the poll interval in the provider settings. Editors can check an order at once with *Fetch translations now* on the job page. Each delivery is imported once, and DigitalTolk is told about the import. A corrected delivery opens the job again for review, also after accept. A language that DigitalTolk cancels or cannot finish aborts its job with the reason. An expired link, a broken file, a file that misses an item or a failed report is tried again on the next check, with one message for each delivery. The import does not need the first job of the order, so a deleted job does not block the other languages.
- DigitalTolk can call `/tmgmt-digitaltolk/callback` when a translation is ready. The site checks the signature and its age, ignores a repeat, and then checks the order after it has answered. A checkbox in the provider settings turns the callback off.
- Draft settings in the provider settings, as in the TYPO3 extension. *Hide new translations* saves a new translation unpublished, or as a draft when the content has a workflow. Draft mode saves translations of moderated content at once as draft revisions, as the user who sent the job. Other content waits for review, and so does a draft that cannot be saved. An update keeps the state of an existing translation, unless TMGMT sets a default moderation state. A *Published* field that all languages share is not changed.
- The token and the connection key can also come from a key of the Key module or from password fields in the provider settings. `settings.php` and the environment variables still come first. The form shows where each value comes from, and its connection check uses the `settings.php` config overrides. The adapter URL cannot change in the form while a value comes from `settings.php` or the environment. Only users who can administer keys can select a key. A changed adapter URL needs the saved values again, and a copy of the provider does not take them.
- Manuals for site owners and editors: installation, configuration with the firewall and key rotation, the editor manual and known problems. A security policy in `SECURITY.md`.
- A release ZIP on each GitHub release, for sites without Composer.
