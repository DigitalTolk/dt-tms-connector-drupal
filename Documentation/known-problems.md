# Known problems

## Setup

**The provider settings say "Not connected".**
Check the adapter URL, the token, the connection key and the tenant. The URL must use HTTPS. The module remembers a failed check for one minute, so wait a minute before you check again.

**"Not connected" with HTTP 403.**
The token belongs to a technical user, and the tenant is missing. Enter the tenant ID from DigitalTolk. DigitalTolk can remember the refused call for up to 5 minutes, so wait before you check again.

**The adapter URL field cannot change.**
The token or the connection key comes from `settings.php` or the environment, and the provider already has a URL. Change the URL on the server together with them.

**"The machine-readable name is already in use" when you add a provider.**
Drupal adds the provider *DigitalTolk* when you turn on the module. Edit that provider instead of adding a new one.

**A language is missing in the checkout.**
The DigitalTolk connection does not accept it, or the Drupal language code differs from the DigitalTolk code. Map the code under *Remote languages mappings*, or ask DigitalTolk to add the language.

## Getting translations back

**Translations do not come back.**
Cron does not run, or it runs less often than the check interval. Make sure cron runs at least every 15 minutes. The callback alone does not import a translation. It only starts a check.

**The job shows "did not import" or a download error.**
The job keeps its state, and the next check tries again. The message shows once for each delivery. If it stays, contact DigitalTolk with the order reference from the job page.

**A corrected translation does not arrive.**
Cron checks an order for 30 days after it finished. If the corrected translation does not show after the next check, contact DigitalTolk with the order reference.

**A cancel in Drupal does not stop the order.**
DigitalTolk cancels an order only while it waits for review. After that, the jobs stay active. Contact DigitalTolk to stop the work.

## Content

**A page with a pending draft cannot be accepted.**
TMGMT sends the text of the latest revision, which is the draft. The accept fails with "This translation cannot be accepted as there is a pending revision in the default translation". Publish the draft, then accept the translation. Draft mode does not change this. The item waits for review.

**Moderated content with Paragraphs cannot be accepted.**
TMGMT refuses the accept while the source has an unpublished draft and the Paragraphs field is not translatable. Publish the source first.

**The path alias is translated as text.**
TMGMT sends the URL alias, for example `/about-us`, to the translator. A translator who changes the slash or adds spaces breaks the URL of the translation. Check the alias in the review form.

**Media in the body text is not translated.**
TMGMT sends only the HTML of the body. Media that is embedded in CKEditor is a separate entity. Media in a media field is sent only when the TMGMT content settings list that field as an embedded entity.

**Layout Builder inline blocks are not translated with the page.**
An inline block is a separate custom block. TMGMT does not send it with the page.

**A long title is refused.**
The review form refuses a translation that is longer than the field allows, for example "The field has 258 characters while the limit is 255". Shorten the text in the review form, then accept it.

**The summary gets a `<p>` around it.**
The review form shows the summary in CKEditor, which adds the paragraph. This is TMGMT behaviour.

**An accepted update goes live at once.**
In review mode, an update keeps the state of the translation. A published translation therefore stays published. The review form shows the planned state as *Published* or *Translation state*, and the editor can change it. Use draft mode if every change needs a review before it goes live.
