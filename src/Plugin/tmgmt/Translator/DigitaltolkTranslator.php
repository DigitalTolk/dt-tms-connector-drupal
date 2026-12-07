<?php

declare(strict_types=1);

namespace Drupal\tmgmt_digitaltolk\Plugin\tmgmt\Translator;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tmgmt\Attribute\TranslatorPlugin;
use Drupal\tmgmt\JobInterface;
use Drupal\tmgmt\MultipleCheckoutInterface;
use Drupal\tmgmt\Translator\AvailableResult;
use Drupal\tmgmt\TranslatorInterface;
use Drupal\tmgmt\TranslatorPluginBase;
use Drupal\tmgmt_digitaltolk\Api\AdapterException;
use Drupal\tmgmt_digitaltolk\Connection;
use Drupal\tmgmt_digitaltolk\DigitaltolkTranslatorUi;
use Drupal\tmgmt_digitaltolk\PackageSender;
use Symfony\Component\DependencyInjection\ContainerInterface;

#[TranslatorPlugin(
  id: 'digitaltolk',
  label: new TranslatableMarkup('DigitalTolk'),
  description: new TranslatableMarkup('Send content to DigitalTolk for translation.'),
  default_settings: [
    'adapter_url' => '',
    'tenant' => '',
    'storage_hosts' => [],
    'poll_interval' => 15,
    'callback' => TRUE,
    'import_mode' => 'review',
    'hide_new_translations' => TRUE,
    'xliff_processing' => TRUE,
    'xliff_cdata' => FALSE,
  ],
  ui: DigitaltolkTranslatorUi::class,
)]
final class DigitaltolkTranslator extends TranslatorPluginBase implements ContainerFactoryPluginInterface, MultipleCheckoutInterface {

  protected Connection $connection;
  protected PackageSender $sender;

  public function __construct(array $configuration, $plugin_id, $plugin_definition, Connection $connection, PackageSender $sender) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->connection = $connection;
    $this->sender = $sender;
  }

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('tmgmt_digitaltolk.connection'),
      $container->get('tmgmt_digitaltolk.package_sender'),
    );
  }

  public function checkAvailable(TranslatorInterface $translator) {
    if (!$this->connection->hasCredentials($translator)) {
      return AvailableResult::no($this->t('@translator needs the token and the connection key. Add them in settings.php, in the environment, in a key or in the provider settings.', ['@translator' => $translator->label()]));
    }
    try {
      $this->connection->ping($translator);
    }
    catch (AdapterException $e) {
      return AvailableResult::no($this->t('@translator cannot reach DigitalTolk: @error', [
        '@translator' => $translator->label(),
        '@error' => $e->getMessage(),
      ]));
    }
    return AvailableResult::yes();
  }

  public function getSupportedRemoteLanguages(TranslatorInterface $translator) {
    $connection = $this->connectionInfo($translator);
    if ($connection === NULL) {
      return [];
    }
    $source = (string) ($connection['source_language'] ?? '');
    $languages = array_unique(array_filter([$source, ...self::targets($connection)]));
    return array_combine($languages, $languages);
  }

  public function getSupportedTargetLanguages(TranslatorInterface $translator, mixed $source_language) {
    $connection = $this->connectionInfo($translator);
    if ($connection === NULL || (string) $source_language !== (string) ($connection['source_language'] ?? '')) {
      return [];
    }
    $languages = array_values(array_diff(self::targets($connection), [(string) $source_language]));
    return array_combine($languages, $languages);
  }

  public function requestTranslation(JobInterface $job): void {
    $this->sender->send([$job]);
  }

  public function requestTranslationMultiple(array $jobs): void {
    $this->sender->send($jobs);
  }

  public function abortTranslation(JobInterface $job): bool {
    $reference = $this->sender->reference($job);
    if ($reference === '') {
      $job->aborted();
      return TRUE;
    }
    try {
      $this->connection->client($job->getTranslator())->cancel($reference);
    }
    catch (AdapterException $e) {
      if ($e->statusCode !== 404) {
        $this->cancelFailed($job, $reference, $e);
        return FALSE;
      }
      $job->addMessage('DigitalTolk has no order @reference, so the jobs are aborted here.', ['@reference' => $reference]);
    }
    foreach ($this->sender->jobsOf($reference) as $sibling) {
      if ($sibling->id() !== $job->id() && $sibling->isActive()) {
        $sibling->aborted('DigitalTolk cancelled order @reference.', ['@reference' => $reference]);
      }
    }
    $job->aborted('DigitalTolk cancelled order @reference.', ['@reference' => $reference]);
    return TRUE;
  }

  private function cancelFailed(JobInterface $job, string $reference, AdapterException $e): void {
    if ($e->statusCode === 409) {
      $job->addMessage('DigitalTolk works on order @reference already, so it cannot be cancelled here. Contact DigitalTolk to stop it.', ['@reference' => $reference], 'error');
      return;
    }
    $job->addMessage('DigitalTolk did not cancel order @reference: @error', [
      '@reference' => $reference,
      '@error' => $e->getMessage(),
    ], 'error');
  }

  private static function targets(array $connection): array {
    return array_map('strval', (array) ($connection['target_languages'] ?? []));
  }

  private function connectionInfo(TranslatorInterface $translator): ?array {
    if (!$this->connection->hasCredentials($translator)) {
      return NULL;
    }
    try {
      return $this->connection->ping($translator);
    }
    catch (AdapterException) {
      return NULL;
    }
  }

}
