# Changelog

All notable changes to this project are listed here. The project uses [semantic versioning](https://semver.org).

## [Unreleased]

### Added

- A client for the DigitalTolk CMS API: ping, packages, uploads, status, downloads, imported and cancel.
- The DigitalTolk translator for TMGMT, with a settings form that shows the connection and its languages.
- A checkout sends one order to DigitalTolk for all target languages that share the source language and the items, with an optional due date and note. The due time is 17:00 on the chosen day in the user's timezone.
- A cancel in TMGMT cancels the whole DigitalTolk order. If DigitalTolk works on the order already, the jobs stay active. If DigitalTolk has no such order, the jobs are aborted.
- A failed ping is remembered for one minute, so pages do not wait for an adapter that is down.
