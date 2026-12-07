# Installation

## Requirements

- Drupal 10.3 or later, or Drupal 11. Drupal 10 gets no security fixes after 2026-12-09, so move to Drupal 11 soon.
- PHP 8.3 or later.
- The Translation Management Tool (TMGMT) 8.x-1.20 or later, with its File translator module (`tmgmt_file`).
- Content translation turned on for each content type, with every language that you need.
- Cron that runs at least every 15 minutes. The module gets the translations back during cron.
- A DigitalTolk account. DigitalTolk gives you the adapter URL, an API token and a connection key. Some sites also get a tenant ID.

## A. Site with Composer (recommended)

The module is in a public GitHub repository. You need no account or token to install it.

1. Add the repository to the `composer.json` of the site:

   ```sh
   composer config repositories.tmgmt_digitaltolk vcs https://github.com/DigitalTolk/dt-tms-connector-drupal
   ```

2. Require the module:

   ```sh
   composer require digitaltolk/tmgmt_digitaltolk:^1.0
   ```

   Composer also installs TMGMT if the site does not have it.

3. Turn on the module at *Extend*, or run `drush pm:install tmgmt_digitaltolk`. Drupal also turns on TMGMT and its File translator.

To update, run `composer update digitaltolk/tmgmt_digitaltolk`, then `drush updatedb`.

## B. Site without Composer: release ZIP

Each release has a ZIP file, `tmgmt_digitaltolk-<version>.zip`. The module needs no other PHP libraries, so the ZIP is all that you need.

1. Install TMGMT from drupal.org first.
2. Download the ZIP from <https://github.com/DigitalTolk/dt-tms-connector-drupal/releases>.
3. Unpack it into the `modules/contrib` folder of the site. On a site with a `web` folder, this is `web/modules/contrib`. The ZIP holds one folder, `tmgmt_digitaltolk`.
4. Turn on the module at *Extend*.

To update, delete the folder `tmgmt_digitaltolk`, unpack the new ZIP in its place, then run the database updates at `/update.php`.

Do not use the ZIP on a site that you manage with Composer. Composer does not know about the module there, and it cannot update it.

## Next steps

1. Store the token and the connection key, and fill in the DigitalTolk provider that Drupal added. See [Configuration](configuration.md).
2. Check that the provider settings say "Connected to" and show your languages.
3. Give the [editor manual](editors.html) to the people who send pages for translation.
