# Configuration

## The token and the connection key

DigitalTolk gives you an API token and a connection key. The module reads each value from the first of these places that holds one:

1. `settings.php`. This is the recommended place:

   ```php
   $settings['tmgmt_digitaltolk'] = [
     'token' => 'the API token from DigitalTolk',
     'connection_key' => 'the connection key from DigitalTolk',
   ];
   ```

2. The environment variables `TMGMT_DIGITALTOLK_TOKEN` and `TMGMT_DIGITALTOLK_CONNECTION_KEY`.
3. A key of the [Key](https://www.drupal.org/project/key) module, selected in the provider settings. The Key module is optional. The provider settings show the key fields only when it is installed, and only to users with the permission "Administer keys".
4. The password fields in the provider settings. Values typed there are saved in the configuration export, so use them only when the other places are not possible. The form never shows a saved value. An empty field keeps the saved value, and a checkbox removes it. If you change the adapter URL, type the values again. A copy of the provider does not take these values.

Anyone with both values can send orders to DigitalTolk in your name. Do not send them by email or chat, and do not commit them to Git.

## The provider

Drupal adds the provider *DigitalTolk* when you turn on the module. Go to *Translation > Providers* and click *Edit* next to *DigitalTolk*.

- **Label**: The name that editors see when they send pages. You can keep "DigitalTolk".
- **Adapter URL**: The address from DigitalTolk. It must use HTTPS. If the token or the connection key comes from `settings.php` or the environment, the form lets you enter the first URL but not change it later. Change it on the server together with them.
- **Tenant**: The tenant ID from DigitalTolk. It is needed when the token belongs to a technical user. Leave it empty otherwise.
- **Extra storage hosts**: Other hosts that file links may point to, one per line. A `*` matches any text. The adapter host and `*.amazonaws.com` are always allowed. Leave it empty unless DigitalTolk tells you otherwise.
- **Check for translations every**: How often cron checks the open orders. The default is 15 minutes. Cron must run at least as often.
- **Accept callbacks from DigitalTolk**: See [Callback](#callback).
- **Import mode and Hide new translations**: See [Drafts](#drafts).
- **Token and connection key**: Shows where each value comes from. See [The token and the connection key](#the-token-and-the-connection-key).

Save the provider. The form then shows "Connected to", the name of the DigitalTolk connection and the languages that it accepts. If it says "Not connected", see [Known problems](known-problems.md).

## Languages

A DigitalTolk connection has one source language and a list of target languages. Editors can only send content in that source language, and only to those target languages.

The module uses the Drupal language code, for example `de` or `fr`. A Drupal code can differ from the DigitalTolk code, for example `pt-br` and `pt-BR`. Then map it under *Remote languages mappings* in the provider settings.

## Cron

Cron checks each open order at the interval in the provider settings. Each check is one call to DigitalTolk. Cron also checks orders that finished in the last 30 days, so a corrected delivery arrives too.

The checks run in the queue `tmgmt_digitaltolk_pull` during cron. If the site runs queues apart from cron, run this queue too.

Editors can also click *Fetch translations now* on the job page. This checks the order at once.

## Drafts

Two provider settings decide the state of an imported translation. They follow the import settings of the DigitalTolk TYPO3 extension.

- **Import mode**:
  - *Review* (default): each translation waits for review in TMGMT, and an editor accepts it.
  - *Drafts*: a translation of content with a content moderation workflow is saved at once as a draft revision. The draft state is the first workflow state that is not published and does not make a default revision. In the editorial workflow, this is *Draft*. The published page does not change until an editor publishes the draft. The module saves the draft as the user who sent the job. Content without a workflow, for example terms, menu links, blocks and configuration, waits for review. This mode needs a content moderation workflow with such a draft state on at least one content type.
- **Hide new translations**: On by default. A new translation is saved unpublished, or in the draft state when the content has a workflow. If the workflow has no draft state, the module uses its first state that is not published. The module does not hide a translation when the *Published* field is shared by all languages, because that would unpublish the source content too. A translation that an editor deleted counts as new.

An update of an existing translation keeps the state of that translation, unless draft mode makes it a draft. If the TMGMT content settings set a default moderation state for the workflow, an update of moderated content gets that state instead. A published translation therefore stays published when an editor accepts an update in review mode. The review form shows the planned state as *Published* or *Translation state*, and the editor can change it.

## Callback

DigitalTolk can call the site when a translation is ready or cancelled: `POST /tmgmt-digitaltolk/callback`. The provider settings show the full address. Give this address to DigitalTolk.

- The call carries no translation. It only makes the site check the order through the API, after the site has answered.
- The site checks the `X-DT-Signature` header before it reads the body. A missing or wrong signature gets `403`. So does a timestamp more than 5 minutes old or more than 60 seconds ahead.
- The site ignores a repeated call. It answers `202`, also for an unknown order.

To turn the callback off, untick *Accept callbacks from DigitalTolk*. When no provider accepts callbacks, the address answers `404`, and cron alone checks the orders. Turn it off when DigitalTolk cannot reach the site.

## Firewall

The site calls DigitalTolk. Allow these outgoing HTTPS connections on port 443:

- The host of the adapter URL.
- `*.amazonaws.com`, where DigitalTolk keeps the files.
- The extra storage hosts in the provider settings, if you set any.

The module accepts only HTTPS. It downloads files only from the hosts above.

The callback comes in from DigitalTolk. DigitalTolk does not publish a fixed list of IP addresses yet, so the signature protects the callback. If the firewall must block incoming calls from unknown addresses, turn the callback off. Cron then gets the translations alone, and a translation can take up to one check interval longer.

## Key rotation

A DigitalTolk connection can have up to 5 active keys at the same time. During a change, each callback carries a signature for every active key, so the site accepts callbacks with the old key and the new key.

To change the connection key:

1. Ask DigitalTolk for a new connection key.
2. Put the new key in the place where the site keeps the old one.
3. Open the provider settings. Make sure they say "Connected to".
4. Tell DigitalTolk that the site uses the new key.
5. DigitalTolk revokes the old key.

To change the API token, do the same steps with a new token. DigitalTolk gives each site its own token, so a revoked token stops only that site.

If a key or a token leaks, ask DigitalTolk to revoke it at once. Then do the steps above.

## Permissions

The module uses the permissions of TMGMT. Each checkout that an editor sends can become a paid order. Give the permissions "Create translation jobs" and "Submit translation jobs" only to people who may order translations. Editors who check translations need "Accept and reject translation jobs".

The provider settings need "Administer translation management". The key fields also need "Administer keys".

## Security

- Keep the token and the connection key in `settings.php` or the environment. Values in the provider form go into the configuration export.
- TMGMT adds a `?key=` to the page URL that DigitalTolk gets when anonymous visitors cannot view the page. DigitalTolk staff can then open the page while the job is active.
- For a test adapter on `localhost`, `127.0.0.1` or `host.docker.internal`, set `'allow_local_http' => TRUE` in the `$settings['tmgmt_digitaltolk']` array. Do not use it on a live site.
