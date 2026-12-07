# DigitalTolk translator for Drupal

A [TMGMT](https://www.drupal.org/project/tmgmt) translator that sends Drupal content to DigitalTolk for translation, and imports the translations.

The module is in development. Installation and use are described when the first release is out.

## Requirements

- Drupal 10.3 or later, or Drupal 11.
- PHP 8.3 or later.
- TMGMT 8.x-1.20 or later, with the File translator (`tmgmt_file`).

## Configuration

The module reads the token and the connection key from the first of these places that holds a value:

1. `settings.php`. This is the recommended place:

   ```php
   $settings['tmgmt_digitaltolk'] = [
     'token' => 'the API token from DigitalTolk',
     'connection_key' => 'the connection key from DigitalTolk',
   ];
   ```

2. The environment variables `TMGMT_DIGITALTOLK_TOKEN` and `TMGMT_DIGITALTOLK_CONNECTION_KEY`.
3. A key of the [Key](https://www.drupal.org/project/key) module, selected in the provider settings. The module is optional. The provider settings offer the key fields only when it is installed, and only to users with the permission "Administer keys".
4. The password fields in the provider settings. Values typed there are saved in the configuration export, so use them only when the other places are not possible. The form never shows a saved value. An empty field keeps it, and a checkbox removes it. If you change the adapter URL, type the values again. A copy of the provider does not take these values.

The provider settings show where each value comes from. If the token or the connection key comes from `settings.php` or the environment, the form does not let you change the adapter URL. Change it together with them on the server.

Then add a provider at *Translation > Providers*:

1. Select the provider plugin *DigitalTolk*.
2. Enter the adapter URL from DigitalTolk.
3. If DigitalTolk gave you a tenant ID, enter it.
4. Save. The form shows the connection name and the languages that DigitalTolk accepts.

## Getting translations back

Cron checks the open DigitalTolk orders every 15 minutes. It also checks orders that were finished in the last 30 days, for corrected deliveries. You can change this time in the provider settings. Cron must run at least as often. Each check is one call per order. A queue worker, `tmgmt_digitaltolk_pull`, runs the checks during cron.

For each language of the order:

- When DigitalTolk has a new delivery, the module downloads the XLIFF file, imports it into the job and tells DigitalTolk that it imported this delivery. The job item then waits for review in TMGMT.
- A delivery is imported once. If DigitalTolk sends a corrected delivery later, the module imports it again, also after an editor accepted the first one. The job and the job item open again and wait for review.
- When DigitalTolk cancels the language or cannot finish it, the module aborts the job with the reason from DigitalTolk.
- If the download link expired or the file does not import or misses an item, the job keeps its state and shows a message once for each delivery. The next check tries again. If the report to DigitalTolk fails, the next check sends it again without a new download.

Editors can also click *Fetch translations now* on the job page. This checks the order at once, unless cron checks it at that moment.

### Drafts

Two provider settings decide the state of an imported translation. They follow the import settings of the DigitalTolk TYPO3 extension.

- *Import mode*:
  - *Review* (default): each translation waits for review in TMGMT, and an editor accepts it.
  - *Drafts*: a translation of content with a content moderation workflow is saved at once as a draft revision. The draft state is the first state of the workflow that is not published and does not make a default revision, for example *Draft* in the editorial workflow. The published page does not change until an editor publishes the draft. The module saves the draft as the user who sent the job. Content without a workflow (for example terms, menu links, blocks and configuration) waits for review. The setting needs a content moderation workflow with such a draft state on at least one content type.
- *Hide new translations* (on by default): a new translation is saved unpublished, or in the draft state when the content has a workflow. If the workflow has no draft state, the module uses its first state that is not published. The module does not hide a translation when the *Published* field is shared by all languages, because that would unpublish the source content too. A translation that an editor deleted counts as new.

An update of an existing translation keeps the state of that translation, unless draft mode makes it a draft. If the TMGMT content settings set a default moderation state for the workflow, an update of moderated content gets that state instead. A published translation therefore stays published when an editor accepts an update in review mode. The review form shows the planned state as *Published* or *Translation state*, and the editor can change it.

If the accept fails in draft mode, for example because the source content has an unpublished draft, a text is too long or the site refuses the save, the job item waits for review and shows the reason.

### Callback

DigitalTolk can call the site when a translation is ready or cancelled: `POST /tmgmt-digitaltolk/callback`. Give this address to DigitalTolk. The provider settings show the full address.

- The call carries no translation. It only makes the site check the order through the authenticated API, after the site has answered.
- The site checks the `X-DT-Signature` header before it reads the body. The header holds a timestamp `t` and one or more `v1` values. Each `v1` is an HMAC-SHA256 of `<t>.<body>`, with the SHA-256 of the connection key as the key. A missing or wrong signature, or a timestamp more than 5 minutes old or 60 seconds ahead, gets `403`.
- The site ignores a call with the same timestamp and body as a call that it accepted in the last 10 minutes. A provider only checks its own orders. If cron checks the same order at that moment, the order goes into the cron queue.
- The site answers `202`, also for an unknown order, so DigitalTolk does not send the call again.
- To turn the callback off, untick *Accept callbacks from DigitalTolk* in the provider settings. When no provider accepts callbacks, the address answers `404`, and cron alone checks the orders. Use this when DigitalTolk cannot reach the site, for example behind a firewall.

The module downloads translations only from the adapter host, from `*.amazonaws.com` and from the storage hosts in the provider settings. The module accepts only HTTPS. For a test adapter on `localhost`, `127.0.0.1` or `host.docker.internal`, set `'allow_local_http' => TRUE` in the same settings array. Do not use it on a live site.

## Development

Run the checks of the CI pipeline in a container:

```sh
docker run --rm -v "$PWD:/module" -e DRUPAL_CORE='^11' drupal:11-php8.3 sh /module/ci/test.sh
```

`DRUPAL_CORE` selects the Drupal version, for example `~10.3.0`. The script builds a Drupal site in `/tmp/site`, then runs PHP_CodeSniffer, PHPStan and PHPUnit.

## Licence

GPL-2.0-or-later. See [LICENSE.txt](LICENSE.txt).
