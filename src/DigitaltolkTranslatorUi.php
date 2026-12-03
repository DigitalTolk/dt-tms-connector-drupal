<?php

declare(strict_types=1);

namespace Drupal\tmgmt_digitaltolk;

use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormStateInterface;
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
    $form['credentials'] = [
      '#type' => 'item',
      '#title' => $this->t('Token and connection key'),
      '#markup' => $this->connection()->hasCredentials($translator)
        ? $this->t('Set in settings.php or in the environment.')
        : $this->t('Missing. Add them to settings.php as described in the README.'),
    ];
    if ($translator->getSetting('adapter_url') && $this->connection()->hasCredentials($translator)) {
      $form['status'] = [
        '#type' => 'item',
        '#title' => $this->t('Connection'),
        '#markup' => $this->status($translator),
      ];
    }
    return $form;
  }

  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $settings = $form['plugin_wrapper']['settings'] ?? [];
    if (!isset($settings['tenant'], $settings['storage_hosts'])) {
      return;
    }
    $tenant = trim((string) $form_state->getValue(['settings', 'tenant']));
    if ($tenant !== '' && preg_match(self::UUID_PATTERN, $tenant) !== 1) {
      $form_state->setError($settings['tenant'], $this->t('The tenant must be a UUID, for example 0f8fad5b-d9cb-469f-a165-70867728950e.'));
    }
    $form_state->setValueForElement($settings['tenant'], $tenant);
    $hosts = preg_split('/\R/', (string) $form_state->getValue(['settings', 'storage_hosts'])) ?: [];
    $form_state->setValueForElement($settings['storage_hosts'], array_values(array_filter(array_map('trim', $hosts))));
  }

  public function checkoutSettingsForm(array $form, FormStateInterface $form_state, JobInterface $job): array {
    $form['due'] = [
      '#type' => 'date',
      '#title' => $this->t('Due date'),
      '#description' => $this->t('Optional. DigitalTolk plans the order for this date.'),
      '#default_value' => $job->getSetting('due'),
      '#attributes' => ['min' => date('Y-m-d', \Drupal::time()->getRequestTime())],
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
    return [
      'reference' => [
        '#type' => 'item',
        '#title' => $this->t('DigitalTolk order'),
        '#markup' => $reference,
      ],
    ];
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

  private function sender(): PackageSender {
    return \Drupal::service('tmgmt_digitaltolk.package_sender');
  }

}
