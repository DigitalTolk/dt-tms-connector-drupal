# DigitalTolk translator for Drupal

A [TMGMT](https://www.drupal.org/project/tmgmt) translator that sends Drupal content to DigitalTolk for translation, and imports the translations.

- Module: `tmgmt_digitaltolk`. Composer package: `digitaltolk/tmgmt_digitaltolk`.
- Drupal 10.3 or later, or Drupal 11. PHP 8.3 or later. TMGMT 8.x-1.20 or later, with the File translator (`tmgmt_file`).
- You need a DigitalTolk account. DigitalTolk gives you the adapter URL, an API token and a connection key.

## How it works

1. An editor adds pages to the TMGMT cart, picks the target languages and sends them to the DigitalTolk provider.
2. The module sends one order to DigitalTolk for all target languages. It holds one XLIFF file with the text of every item.
3. DigitalTolk translates the order. When a language is ready, DigitalTolk calls the site back, if the callback is on.
4. Cron checks the open orders. It downloads each delivered language, imports it into its TMGMT job and tells DigitalTolk.
5. In review mode, an editor checks each translation in TMGMT and accepts it. In draft mode, moderated content is saved at once as a draft revision.

With the default settings, a new translation is saved unpublished or as a draft. In review mode, an accepted update of a published translation goes live at once.

## Documentation

- [Installation](Documentation/installation.md)
- [Configuration](Documentation/configuration.md): the token and the key, the provider, languages, cron, drafts, the callback, the firewall, key rotation and permissions.
- [Editor manual](Documentation/editors.html): send pages, follow an order, review and publish, cancel. Open the file in a browser.
- [Known problems](Documentation/known-problems.md)
- [Changelog](CHANGELOG.md)

## Install

```sh
composer config repositories.tmgmt_digitaltolk vcs https://github.com/DigitalTolk/dt-tms-connector-drupal
composer require digitaltolk/tmgmt_digitaltolk:^1.0
drush pm:install tmgmt_digitaltolk
```

You can also install the release ZIP from [GitHub releases](https://github.com/DigitalTolk/dt-tms-connector-drupal/releases): with Composer from an artifact folder, or unpacked into `modules/contrib` on a site without Composer. See [Installation](Documentation/installation.md).

Then store the token and the connection key in `settings.php`, and fill in the DigitalTolk provider at *Translation > Providers*. See [Configuration](Documentation/configuration.md).

## Data sent to DigitalTolk

- The text of the items in the checkout, as the TMGMT XLIFF export holds it.
- For each item: its type, its title, its URL and the time of its last change.
- The source and target languages, the due date and the note that the editor writes.

The module sends nothing else. It calls DigitalTolk only when someone opens the provider settings or sends, checks or cancels an order, when cron runs, or when a callback arrives.

## Development

Run the checks of the CI pipeline in a container:

```sh
docker run --rm -v "$PWD:/module" -e DRUPAL_CORE='^11' drupal:11-php8.3 sh /module/ci/test.sh
```

`DRUPAL_CORE` selects the Drupal version, for example `~10.3.0`. The script builds a Drupal site in `/tmp/site`, then runs PHP_CodeSniffer, PHPStan and PHPUnit.

## Release

1. Move the entries under `[Unreleased]` in `CHANGELOG.md` to a new version.
2. Push an annotated tag such as `1.0.1` to GitHub.
3. The `Release` workflow builds `tmgmt_digitaltolk-<version>.zip` with `ci/release-zip.sh`. The ZIP holds the version in `tmgmt_digitaltolk.info.yml` and `composer.json`, so it also works in a Composer artifact folder. It leaves out the files that `.gitattributes` marks `export-ignore`. The workflow publishes a GitHub release with the ZIP and the changelog section of the version.
4. Tell the customers to run `composer update digitaltolk/tmgmt_digitaltolk`, or to unpack the new ZIP.

## Security

Report security problems privately. See [SECURITY.md](SECURITY.md).

## Licence

Copyright (c) 2026 DigitalTolk.

This program is free software. You can redistribute it and modify it under the terms of the GNU General Public License, version 2 or (at your option) any later version. See [LICENSE.txt](LICENSE.txt).

Drupal is a registered trademark of Dries Buytaert. This project is not affiliated with or endorsed by the Drupal project.
