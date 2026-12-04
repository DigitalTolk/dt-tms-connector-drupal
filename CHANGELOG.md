# Changelog

All notable changes to this project are listed here. The project uses [semantic versioning](https://semver.org).

## [Unreleased]

### Added

- A client for the DigitalTolk CMS API: ping, packages, uploads, status, downloads, imported and cancel.
- The DigitalTolk translator for TMGMT, with a settings form that shows the connection and its languages.
- A checkout sends one order to DigitalTolk for all target languages that share the source language and the items, with an optional due date and note. The due time is 17:00 on the chosen day in the user's timezone.
- A cancel in TMGMT cancels the whole DigitalTolk order. If DigitalTolk works on the order already, the jobs stay active. If DigitalTolk has no such order, the jobs are aborted.
- A failed ping is remembered for one minute, so pages do not wait for an adapter that is down.
- The token and the connection key can also come from a key of the Key module or from password fields in the provider settings. `settings.php` and the environment variables still come first. The form shows where each value comes from, and its connection check uses the `settings.php` config overrides. Only users who can administer keys can select a key. A changed adapter URL needs the saved values again, and a copy of the provider does not take them.
