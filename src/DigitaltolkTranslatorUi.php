<?php

declare(strict_types=1);

namespace Drupal\tmgmt_digitaltolk;

use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\tmgmt\JobInterface;
use Drupal\tmgmt\TranslatorInterface;
use Drupal\tmgmt\TranslatorPluginUiBase;
use Drupal\tmgmt_digitaltolk\Api\AdapterException;

final class DigitaltolkTranslatorUi extends TranslatorPluginUiBase {

  private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form_object = $form_state->getFormObject();
    assert($form_object instanceof EntityFormInterface);
    $translator = $form_object->getEntity();
    assert($translator instanceof TranslatorInterface);
    $form['adapter_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Adapter URL'),
      '#description' => $this->t('The address of the DigitalTolk CMS API. DigitalTolk gives it to you.'),
      '#default_value' => $translator->getSetting('adapter_url'),
      '#required' => TRUE,
    ];
    $form['tenant'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Tenant'),
      '#description' => $this->t('The DigitalTolk tenant UUID, if DigitalTolk gives you one. Leave it empty otherwise.'),
      '#default_value' => $translator->getSetting('tenant'),
    ];
    $form['storage_hosts'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Extra storage hosts'),
      '#description' => $this->t('Other hosts that file links may point to, one per line. A * matches any text. The adapter host and *.amazonaws.com are always allowed.'),
      '#default_value' => implode("\n", (array) $translator->getSetting('storage_hosts')),
      '#rows' => 2,
    ];
    $form['poll_interval'] = [
      '#type' => 'number',
      '#title' => $this->t('Check for translations every'),
      '#field_suffix' => $this->t('minutes'),
      '#description' => $this->t('Cron checks open orders this often. Cron must run at least as often.'),
      '#default_value' => PackagePuller::interval($translator),
      '#min' => 1,
      '#max' => 1440,
      '#required' => TRUE,
    ];
    $form['callback'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Accept callbacks from DigitalTolk'),
      '#description' => $this->t('DigitalTolk calls @url when a translation is ready, and the site checks the order at once. Give this address to DigitalTolk. Without callbacks, only cron checks the orders.', [
        '@url' => Url::fromRoute('tmgmt_digitaltolk.callback', [], ['absolute' => TRUE])->toString(),
      ]),
      '#default_value' => $translator->getSetting('callback') !== FALSE,
    ];
    $form['import_mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Import mode'),
      '#options' => [
        ImportState::REVIEW => $this->t('Review: an editor checks and accepts each translation in TMGMT'),
        ImportState::DRAFT => $this->t('Drafts: translations of content with a workflow are saved at once as drafts'),
      ],
      '#description' => $this->t('Draft mode needs a content moderation workflow. Content without a workflow waits for review in both modes.'),
      '#default_value' => ImportState::draftMode($translator) ? ImportState::DRAFT : ImportState::REVIEW,
    ];
    $form['hide_new_translations'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Hide new translations'),
      '#description' => $this->t('A new translation is saved unpublished, or as a draft when the content has a workflow. An update keeps the state of the translation.'),
      '#default_value' => $translator->getSetting('hide_new_translations') !== FALSE,
    ];
    $effective = $this->effective($translator);
    $form['credentials'] = [
      '#type' => 'item',
      '#title' => $this->t('Token and connection key'),
      '#description' => $this->t('The token and the connection key come from settings.php first, then from the environment, then from a selected key, then from the fields below. Values that you type below are saved in the configuration export.'),
      'sources' => ['#theme' => 'item_list', '#items' => $this->sources($effective)],
    ];
    $keys = \Drupal::moduleHandler()->moduleExists('key');
    $keyAccess = \Drupal::currentUser()->hasPermission('administer keys');
    $stored = FALSE;
    foreach ($this->secretLabels() as $name => $label) {
      if ($keys) {
        $form[$name . '_key_id'] = [
          '#type' => 'key_select',
          '#title' => $this->t('Key for the @secret', ['@secret' => $label]),
          '#empty_option' => $this->t('- None -'),
          '#key_filters' => ['type' => 'authentication'],
          '#default_value' => (string) $translator->getSetting($name . '_key_id'),
          '#access' => $keyAccess,
        ];
      }
      $hasValue = !$translator->isNew() && (string) $translator->getSetting($name) !== '';
      $stored = $stored || $hasValue;
      $form[$name] = [
        '#type' => 'password',
        '#title' => $this->t('@secret', ['@secret' => ucfirst($label)]),
        '#description' => $hasValue
          ? $this->t('A value is saved. Leave the field empty to keep it.')
          : $this->t('Only if settings.php, the environment or a key does not hold it.'),
        '#attributes' => ['autocomplete' => 'new-password'],
      ];
    }
    $form['clear_secrets'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Remove the token and the connection key saved in this form'),
      '#access' => $stored,
    ];
    if ($effective->getSetting('adapter_url') && $this->connection()->hasCredentials($effective)) {
      $form['status'] = [
        '#type' => 'item',
        '#title' => $this->t('Connection'),
        '#markup' => $this->status($effective),
      ];
    }
    return $form;
  }

  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $settings = $form['plugin_wrapper']['settings'] ?? [];
    if (!isset($settings['tenant'], $settings['storage_hosts'], $settings['token'], $settings['connection_key'])) {
      return;
    }
    $this->validateSecrets($settings, $form_state);
    foreach (['clear_secrets', 'credentials', 'status'] as $display) {
      $form_state->unsetValue(['settings', $display]);
    }
    $tenant = trim((string) $form_state->getValue(['settings', 'tenant']));
    if ($tenant !== '' && preg_match(self::UUID_PATTERN, $tenant) !== 1) {
      $form_state->setError($settings['tenant'], $this->t('The tenant must be a UUID, for example 0f8fad5b-d9cb-469f-a165-70867728950e.'));
    }
    $form_state->setValueForElement($settings['tenant'], $tenant);
    if (isset($settings['callback'])) {
      $form_state->setValueForElement($settings['callback'], (bool) $form_state->getValue(['settings', 'callback']));
    }
    if (isset($settings['import_mode'])) {
      $mode = $form_state->getValue(['settings', 'import_mode']) === ImportState::DRAFT ? ImportState::DRAFT : ImportState::REVIEW;
      if ($mode === ImportState::DRAFT && !$this->importState()->hasWorkflow()) {
        $form_state->setError($settings['import_mode'], $this->t('Draft mode needs a content moderation workflow. Install Content Moderation and add a workflow to your content types first.'));
      }
      $form_state->setValueForElement($settings['import_mode'], $mode);
    }
    if (isset($settings['hide_new_translations'])) {
      $hide = (bool) $form_state->getValue(['settings', 'hide_new_translations']);
      $form_state->setValueForElement($settings['hide_new_translations'], $hide);
    }
    if (isset($settings['poll_interval'])) {
      $interval = (int) $form_state->getValue(['settings', 'poll_interval']);
      $form_state->setValueForElement($settings['poll_interval'], $interval);
    }
    $hosts = preg_split('/\R/', (string) $form_state->getValue(['settings', 'storage_hosts'])) ?: [];
    $form_state->setValueForElement($settings['storage_hosts'], array_values(array_filter(array_map('trim', $hosts))));
  }

  private function validateSecrets(array $settings, FormStateInterface $form_state): void {
    $stored = $this->stored($form_state);
    $url = trim((string) $form_state->getValue(['settings', 'adapter_url']));
    $storedUrl = trim((string) $stored?->getSetting('adapter_url'));
    $moved = $storedUrl !== '' && $storedUrl !== $url;
    $keyAccess = \Drupal::currentUser()->hasPermission('administer keys');
    $clear = (bool) $form_state->getValue(['settings', 'clear_secrets']);
    foreach ($this->secretLabels() as $name => $label) {
      $value = trim((string) $form_state->getValue(['settings', $name]));
      if ($clear) {
        $value = '';
      }
      elseif ($value === '' && $stored !== NULL) {
        $value = (string) $stored->getSetting($name);
        if ($value !== '' && $moved) {
          $form_state->setError($settings[$name], $this->t('The adapter URL changed. Type the @secret again.', ['@secret' => $label]));
        }
      }
      $form_state->setValueForElement($settings[$name], $value);
      $keyId = (string) ($stored?->getSetting($name . '_key_id') ?? '');
      if (isset($settings[$name . '_key_id']) && !$keyAccess) {
        $form_state->setValueForElement($settings[$name . '_key_id'], $keyId);
      }
      if ($keyId !== '' && $moved && !$keyAccess) {
        $form_state->setError($settings['adapter_url'], $this->t('A key is selected for the @secret. Only a user who can administer keys can change the adapter URL.', ['@secret' => $label]));
      }
    }
    if ($moved && $stored !== NULL && array_intersect($this->connection()->sources($stored), ['settings', 'environment']) !== []) {
      $form_state->setError($settings['adapter_url'], $this->t('The token or the connection key comes from settings.php or the environment, so the adapter URL cannot change here. Ask your developer to change it together with them.'));
    }
  }

  public static function validateDue(array &$element, FormStateInterface $form_state): void {
    $due = (string) ($element['#value'] ?? '');
    if ($due !== '' && $due < date('Y-m-d', \Drupal::time()->getRequestTime())) {
      $form_state->setError($element, new TranslatableMarkup('The due date cannot be in the past.'));
    }
  }

  public function checkoutSettingsForm(array $form, FormStateInterface $form_state, JobInterface $job): array {
    $form['due'] = [
      '#type' => 'date',
      '#title' => $this->t('Due date'),
      '#description' => $this->t('Optional. DigitalTolk plans the order for this date.'),
      '#default_value' => $job->getSetting('due'),
      '#attributes' => ['min' => date('Y-m-d', \Drupal::time()->getRequestTime())],
      '#element_validate' => [[static::class, 'validateDue']],
    ];
    $form['note'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Note for DigitalTolk'),
      '#default_value' => $job->getSetting('note'),
      '#rows' => 3,
      '#maxlength' => 2000,
    ];
    return $form;
  }

  public function checkoutInfo(JobInterface $job): array {
    $reference = $this->sender()->reference($job);
    if ($reference === '') {
      return [];
    }
    $info = [
      'reference' => [
        '#type' => 'item',
        '#title' => $this->t('DigitalTolk order'),
        '#markup' => $reference,
      ],
    ];
    if ($job->isActive() || $job->isFinished()) {
      $info['fetch'] = [
        '#type' => 'submit',
        '#value' => $this->t('Fetch translations now'),
        '#submit' => [[self::class, 'fetchNow']],
        '#limit_validation_errors' => [],
      ];
    }
    return $info;
  }

  public static function fetchNow(array &$form, FormStateInterface $form_state): void {
    $form_object = $form_state->getFormObject();
    assert($form_object instanceof EntityFormInterface);
    $job = $form_object->getEntity();
    assert($job instanceof JobInterface);
    $reference = \Drupal::service('tmgmt_digitaltolk.package_sender')->reference($job);
    try {
      $ran = \Drupal::service('tmgmt_digitaltolk.package_puller')->pull($reference);
    }
    catch (AdapterException $e) {
      \Drupal::messenger()->addError(new TranslatableMarkup('DigitalTolk order @reference was not checked: @error', [
        '@reference' => $reference,
        '@error' => $e->getMessage(),
      ]));
      return;
    }
    if (!$ran) {
      \Drupal::messenger()->addWarning(new TranslatableMarkup('A check of DigitalTolk order @reference is already running. Try again in a minute.', ['@reference' => $reference]));
      return;
    }
    \Drupal::messenger()->addStatus(new TranslatableMarkup('Checked DigitalTolk order @reference.', ['@reference' => $reference]));
  }

  private function secretLabels(): array {
    return [
      'token' => (string) $this->t('token'),
      'connection_key' => (string) $this->t('connection key'),
    ];
  }

  private function sources(TranslatorInterface $translator): array {
    $items = [];
    foreach ($this->connection()->sources($translator) as $name => $source) {
      $label = ucfirst($this->secretLabels()[$name]);
      $items[] = match ($source) {
        'settings' => $this->t('@secret: from settings.php', ['@secret' => $label]),
        'environment' => $this->t('@secret: from the environment variable @variable', [
          '@secret' => $label,
          '@variable' => Connection::SECRETS[$name],
        ]),
        'key' => $this->t('@secret: from the key @key', [
          '@secret' => $label,
          '@key' => (string) $translator->getSetting($name . '_key_id'),
        ]),
        'form' => $this->t('@secret: saved in this form', ['@secret' => $label]),
        default => $this->t('@secret: missing', ['@secret' => $label]),
      };
    }
    return $items;
  }

  private function stored(FormStateInterface $form_state): ?TranslatorInterface {
    $form_object = $form_state->getFormObject();
    assert($form_object instanceof EntityFormInterface);
    $id = $form_object->getEntity()->getOriginalId();
    if ($id === NULL) {
      return NULL;
    }
    $storage = \Drupal::entityTypeManager()->getStorage('tmgmt_translator');
    assert($storage instanceof ConfigEntityStorageInterface);
    $stored = $storage->loadOverrideFree($id);
    return $stored instanceof TranslatorInterface && $stored->getPluginId() === 'digitaltolk' ? $stored : NULL;
  }

  private function effective(TranslatorInterface $translator): TranslatorInterface {
    if ($translator->isNew()) {
      $copy = clone $translator;
      $copy->setSettings(array_diff_key($translator->getSettings(), Connection::SECRETS));
      return $copy;
    }
    $loaded = \Drupal::entityTypeManager()->getStorage('tmgmt_translator')->load($translator->id());
    return $loaded instanceof TranslatorInterface ? $loaded : $translator;
  }

  private function status(TranslatorInterface $translator): string {
    try {
      $info = $this->connection()->ping($translator, TRUE);
    }
    catch (AdapterException $e) {
      return (string) $this->t('Not connected: @error', ['@error' => $e->getMessage()]);
    }
    return (string) $this->t('Connected to @connection. Source language @source, target languages @targets.', [
      '@connection' => (string) ($info['connection'] ?? ''),
      '@source' => (string) ($info['source_language'] ?? ''),
      '@targets' => implode(', ', array_map('strval', (array) ($info['target_languages'] ?? []))),
    ]);
  }

  private function connection(): Connection {
    return \Drupal::service('tmgmt_digitaltolk.connection');
  }

  private function importState(): ImportState {
    return \Drupal::service('tmgmt_digitaltolk.import_state');
  }

  private function sender(): PackageSender {
    return \Drupal::service('tmgmt_digitaltolk.package_sender');
  }

}
