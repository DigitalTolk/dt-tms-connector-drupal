<?php

declare(strict_types=1);

namespace Drupal\tmgmt_digitaltolk;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\tmgmt\JobInterface;
use Drupal\tmgmt\JobItemInterface;
use Drupal\tmgmt\RemoteMappingInterface;
use Drupal\tmgmt\TranslatorInterface;
use Drupal\tmgmt_digitaltolk\Api\AdapterClient;
use Drupal\tmgmt_digitaltolk\Api\AdapterException;

final class PackageSender {

  public const FILE = 'export.xlf';
  public const XLIFF_ITEM = 'tmgmt_digitaltolk_xliff_item';
  private const MAX_TEXT = 500;
  private const DUE_TIME = '17:00';

  public function __construct(
    private readonly Connection $connection,
    private readonly PluginManagerInterface $formats,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
  ) {
  }

  public function send(array $jobs): void {
    $groups = [];
    foreach ($jobs as $job) {
      $keys = array_map(static fn (JobItemInterface $item): string => self::itemKey($item), $job->getItems());
      sort($keys);
      $groups[$job->getSourceLangcode() . "\n" . implode("\n", $keys)][] = $job;
    }
    foreach ($groups as $group) {
      $this->sendPackage($group);
    }
  }

  private function sendPackage(array $jobs): void {
    $first = $jobs[0];
    $translator = $first->getTranslator();
    $reference = sprintf('drupal-%d-%d', $first->id(), $this->time->getCurrentTime());
    try {
      $xliff = $this->formats->createInstance('xlf')->export($first);
      $manifest = $this->manifest($translator, $jobs);
      $client = $this->connection->client($translator);
      $package = $client->startPackage($reference, [['path' => self::FILE, 'size' => strlen($xliff)]]);
      $client->upload($package['uploads'][0] ?? [], $xliff);
      self::complete($client, $reference, $manifest);
    }
    catch (\Exception $e) {
      foreach ($jobs as $job) {
        $job->rejected('DigitalTolk did not accept the order: @error', ['@error' => $e->getMessage()]);
      }
      return;
    }
    $xliffItems = [];
    foreach ($first->getItems() as $item) {
      $xliffItems[self::itemKey($item)] = (string) $item->id();
    }
    foreach ($jobs as $job) {
      $language = $translator->mapToRemoteLanguage($job->getTargetLangcode());
      foreach ($job->getItems() as $item) {
        $item->addRemoteMapping(NULL, $reference, [
          'remote_identifier_2' => $language,
          'remote_data' => [self::XLIFF_ITEM => $xliffItems[self::itemKey($item)] ?? ''],
        ]);
      }
      $job->submitted('Sent to DigitalTolk as order @reference.', ['@reference' => $reference]);
    }
  }

  private static function complete(AdapterClient $client, string $reference, array $manifest): void {
    try {
      $client->complete($reference, $manifest);
    }
    catch (AdapterException $e) {
      if ($e->statusCode !== 0 && $e->statusCode < 500) {
        throw $e;
      }
      try {
        $client->complete($reference, $manifest);
      }
      catch (AdapterException $retry) {
        if ($retry->statusCode !== 409) {
          throw $retry;
        }
      }
    }
  }

  public function reference(JobInterface $job): string {
    foreach ($job->getRemoteMappings() as $mapping) {
      return (string) $mapping->getRemoteIdentifier1();
    }
    return '';
  }

  public function jobsOf(string $reference): array {
    $jobs = [];
    $mappings = $this->entityTypeManager->getStorage('tmgmt_remote')->loadByProperties(['remote_identifier_1' => $reference]);
    foreach ($mappings as $mapping) {
      $job = $mapping instanceof RemoteMappingInterface ? $mapping->getJob() : NULL;
      if ($job instanceof JobInterface) {
        $jobs[$job->id()] = $job;
      }
    }
    ksort($jobs);
    return array_values($jobs);
  }

  private function manifest(TranslatorInterface $translator, array $jobs): array {
    $first = $jobs[0];
    $targets = array_map(static fn (JobInterface $job): string => (string) $translator->mapToRemoteLanguage($job->getTargetLangcode()), $jobs);
    $manifest = [
      'source_language' => (string) $translator->mapToRemoteLanguage($first->getSourceLangcode()),
      'target_languages' => array_values(array_unique($targets)),
      'items' => array_values(array_map(fn (JobItemInterface $item): array => $this->item($item), $first->getItems())),
    ];
    $due = self::due((string) $first->getSetting('due'));
    if ($due !== '') {
      $manifest['due'] = $due;
    }
    $note = trim((string) $first->getSetting('note'));
    if ($note !== '') {
      $manifest['note'] = $note;
    }
    return $manifest;
  }

  private function item(JobItemInterface $item): array {
    $data = [
      'id' => self::itemKey($item),
      'type' => mb_substr((string) $item->getSourceType(), 0, self::MAX_TEXT),
      'title' => mb_substr((string) $item->getSourceLabel(), 0, self::MAX_TEXT),
      'files' => [self::FILE],
    ];
    $url = $item->getSourceUrl();
    if ($url !== NULL) {
      $data['url'] = $url->setAbsolute()->toString();
    }
    $version = $this->sourceVersion($item);
    if ($version !== '') {
      $data['source_version'] = $version;
    }
    return $data;
  }

  public static function due(string $date): string {
    $due = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . self::DUE_TIME, new \DateTimeZone(date_default_timezone_get()));
    if ($due === FALSE || $due->format('Y-m-d') !== $date) {
      return '';
    }
    return $due->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
  }

  public static function itemKey(JobItemInterface $item): string {
    return $item->getPlugin() . ':' . $item->getItemType() . ':' . $item->getItemId();
  }

  private function sourceVersion(JobItemInterface $item): string {
    if ($item->getPlugin() !== 'content' || !$this->entityTypeManager->hasDefinition($item->getItemType())) {
      return '';
    }
    $entity = $this->entityTypeManager->getStorage($item->getItemType())->load($item->getItemId());
    return $entity instanceof EntityChangedInterface ? (string) $entity->getChangedTime() : '';
  }

}
