# DigitalTolk translator for Drupal

A [TMGMT](https://www.drupal.org/project/tmgmt) translator that sends Drupal content to DigitalTolk for translation, and imports the translations.

The module is in development. Installation and use are described when the first release is out.

## Requirements

- Drupal 10.3 or later, or Drupal 11.
- PHP 8.3 or later.
- TMGMT 8.x-1.20 or later, with the File translator (`tmgmt_file`).

## Configuration

Keep the credentials out of the configuration export. Put them in `settings.php`:

```php
$settings['tmgmt_digitaltolk'] = [
  'token' => 'the API token from DigitalTolk',
  'connection_key' => 'the connection key from DigitalTolk',
];
```

If a key is empty, the module reads the environment variables `TMGMT_DIGITALTOLK_TOKEN` and `TMGMT_DIGITALTOLK_CONNECTION_KEY`.

Then add a provider at *Translation > Providers*:

1. Select the provider plugin *DigitalTolk*.
2. Enter the adapter URL from DigitalTolk.
3. If DigitalTolk gave you a tenant ID, enter it.
4. Save. The form shows the connection name and the languages that DigitalTolk accepts.

The module downloads translations only from the adapter host, from `*.amazonaws.com` and from the storage hosts in the provider settings. The module accepts only HTTPS. For a test adapter on `localhost`, `127.0.0.1` or `host.docker.internal`, set `'allow_local_http' => TRUE` in the same settings array. Do not use it on a live site.

## Development

Run the checks of the CI pipeline in a container:

```sh
docker run --rm -v "$PWD:/module" -e DRUPAL_CORE='^11' drupal:11-php8.3 sh /module/ci/test.sh
```

`DRUPAL_CORE` selects the Drupal version, for example `~10.3.0`. The script builds a Drupal site in `/tmp/site`, then runs PHP_CodeSniffer, PHPStan and PHPUnit.

## Licence

GPL-2.0-or-later. See [LICENSE.txt](LICENSE.txt).
