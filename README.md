# DigitalTolk translator for Drupal

A [TMGMT](https://www.drupal.org/project/tmgmt) translator that sends Drupal content to DigitalTolk for translation, and imports the translations.

The module is in development. Installation and use are described when the first release is out.

## Requirements

- Drupal 10.3 or later, or Drupal 11.
- PHP 8.3 or later.
- TMGMT 8.x-1.20 or later, with the File translator (`tmgmt_file`).

## Development

Run the checks of the CI pipeline in a container:

```sh
docker run --rm -v "$PWD:/module" -e DRUPAL_CORE='^11' drupal:11-php8.3 sh /module/ci/test.sh
```

`DRUPAL_CORE` selects the Drupal version, for example `~10.3.0`. The script builds a Drupal site in `/tmp/site`, then runs PHP_CodeSniffer, PHPStan and PHPUnit.

## Licence

GPL-2.0-or-later. See [LICENSE.txt](LICENSE.txt).
