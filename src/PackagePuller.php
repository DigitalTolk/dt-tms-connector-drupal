<?php

declare(strict_types=1);

namespace Drupal\tmgmt_digitaltolk;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\State\StateInterface;
use Drupal\tmgmt\Data;
use Drupal\tmgmt\JobInterface;
use Drupal\tmgmt\JobItemInterface;
use Drupal\tmgmt\RemoteMappingInterface;
use Drupal\tmgmt\TranslatorInterface;
use Drupal\tmgmt_digitaltolk\Api\AdapterClient;
use Drupal\tmgmt_digitaltolk\Api\AdapterException;

final class PackagePuller {

  public const QUEUE = 'tmgmt_digitaltolk_pull';
  public const DEFAULT_INTERVAL = 15;
  private const LAST_POLL = 'tmgmt_digitaltolk.last_poll';
  private const REMOTE_DATA = 'digitaltolk';
  private const PROBLEM = 'tmgmt_digitaltolk_problem';
  private const LOCK_SECONDS = 300.0;
  private const FINISHED_DAYS = 30;
  private const FILE_TYPES = ['xlf', 'xliff', 'xml'];
  private const STOPPED = ['cancelled', 'failed'];
  private const DELIVERED = ['ready', 'collected'];
  private const XLIFF_NS = 'urn:oasis:names:tc:xliff:document:1.2';

  public function __construct(
    private readonly Connection $connection,
    private readonly PackageSender $sender,
    private readonly PluginManagerInterface $formats,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Data $data,
    private readonly StateInterface $state,
    private readonly QueueFactory $queues,
    private readonly LockBackendInterface $lock,
    private readonly TimeInterface $time,
    private readonly ImportState $importState,
  ) {
  }

  public static function interval(TranslatorInterface $translator): int {
    return max(1, (int) ($translator->getSetting('poll_interval') ?: self::DEFAULT_INTERVAL));
  }

  public function queueOpenOrders(): void {
    $now = $this->time->getCurrentTime();
    $last = (array) $this->state->get(self::LAST_POLL, []);
    $queue = $this->queues->get(self::QUEUE);
    $translators = $this->entityTypeManager->getStorage('tmgmt_translator')->loadByProperties(['plugin' => 'digitaltolk']);
    foreach ($translators as $id => $translator) {
      if (!$translator instanceof TranslatorInterface || $now - (int) ($last[$id] ?? 0) < self::interval($translator) * 60) {
        continue;
      }
      foreach ($this->openReferences((string) $id) as $reference) {
        $queue->createItem($reference);
      }
      $last[$id] = $now;
    }
    $this->state->set(self::LAST_POLL, $last);
  }

  public function pull(string $reference): bool {
    $jobs = $this->sender->jobsOf($reference);
    if ($jobs === [] || !$jobs[0]->hasTranslator()) {
      return TRUE;
    }
    $lock = 'tmgmt_digitaltolk_pull:' . $reference;
    if (!$this->lock->acquire($lock, self::LOCK_SECONDS)) {
      return FALSE;
    }
    try {
      $client = $this->connection->client($jobs[0]->getTranslator());
      $languages = [];
      foreach ((array) ($client->status($reference)['languages'] ?? []) as $language) {
        if (is_array($language)) {
          $languages[(string) ($language['language'] ?? '')] = $language;
        }
      }
      foreach ($jobs as $job) {
        $remote = $languages[$this->language($job)] ?? NULL;
        if ($remote !== NULL) {
          $this->apply($client, $reference, $job, $remote);
        }
      }
    }
    finally {
      $this->lock->release($lock);
    }
    return TRUE;
  }

  private function openReferences(string $translator): array {
    $storage = $this->entityTypeManager->getStorage('tmgmt_job');
    $query = $storage->getQuery()->accessCheck(FALSE)->condition('translator', $translator);
    $finished = $query->andConditionGroup()
      ->condition('state', JobInterface::STATE_FINISHED)
      ->condition('changed', $this->time->getCurrentTime() - self::FINISHED_DAYS * 86400, '>=');
    $open = $query->orConditionGroup()
      ->condition('state', JobInterface::STATE_ACTIVE)
      ->condition($finished);
    $ids = $query->condition($open)->sort('tjid')->execute();
    $references = [];
    foreach ($storage->loadMultiple($ids) as $job) {
      $reference = $job instanceof JobInterface ? $this->sender->reference($job) : '';
      if ($reference !== '') {
        $references[$reference] = $reference;
      }
    }
    return array_values($references);
  }

  private function apply(AdapterClient $client, string $reference, JobInterface $job, array $remote): void {
    $state = (string) ($remote['state'] ?? '');
    if (in_array($state, self::STOPPED, TRUE)) {
      $this->stop($job, $state, trim((string) ($remote['error'] ?? '')));
      return;
    }
    if (!in_array($state, self::DELIVERED, TRUE)) {
      return;
    }
    $deliveryId = (string) ($remote['delivery_id'] ?? '');
    [$imported, $reported] = $this->delivery($job);
    if ($state === 'ready' && self::isNew($imported, $deliveryId)) {
      if (!$this->import($client, $job, $remote, $imported !== NULL)) {
        return;
      }
      $this->remember($job, $deliveryId, FALSE);
      [$imported, $reported] = [$deliveryId, FALSE];
    }
    if ($imported !== NULL && !$reported) {
      $this->report($client, $reference, $job, $imported);
    }
  }

  private static function isNew(?string $imported, string $deliveryId): bool {
    return $deliveryId !== '' ? $deliveryId !== $imported : $imported === NULL;
  }

  private function stop(JobInterface $job, string $state, string $reason): void {
    if (!$job->isActive()) {
      return;
    }
    $message = $state === 'cancelled'
      ? 'DigitalTolk cancelled the translation to @language.'
      : 'DigitalTolk could not finish the translation to @language.';
    $variables = ['@language' => $job->getTargetLangcode()];
    if ($reason !== '') {
      $message .= ' Reason: @reason';
      $variables['@reason'] = $reason;
    }
    $job->aborted($message, $variables, $state === 'cancelled' ? 'warning' : 'error');
  }

  private function import(AdapterClient $client, JobInterface $job, array $remote, bool $again): bool {
    if (!$job->isActive() && !$job->isFinished()) {
      return FALSE;
    }
    $url = self::fileUrl($remote);
    if ($url === '') {
      $this->problem($job, $remote, 'DigitalTolk marked the translation as ready but sent no XLIFF file.', [], 'error');
      return FALSE;
    }
    try {
      $file = $client->download($url);
    }
    catch (AdapterException $e) {
      $this->problem($job, $remote, 'The translation file could not be downloaded. The next check tries again. @error', ['@error' => $e->getMessage()], 'warning');
      return FALSE;
    }
    $translations = $this->translations($file, $job);
    $sent = array_filter($job->getItems(), static fn (JobItemInterface $item): bool => self::xliffItem($item) !== '');
    if ($translations === [] || array_diff(array_keys($sent), array_keys($translations)) !== []) {
      $this->problem($job, $remote, 'The translation file from DigitalTolk did not import. The next check tries again.', [], 'error');
      return FALSE;
    }
    if ($again) {
      $this->reopen($job, $translations);
    }
    $translator = $job->getTranslator();
    foreach ($job->getItems() as $item) {
      if (isset($translations[$item->id()])) {
        $this->importState->plan($item, $translator);
        $item->addTranslatedData($translations[$item->id()]);
        $this->importState->acceptDraft($item, $translator);
      }
    }
    $job->addMessage('Imported the translation from DigitalTolk.');
    return TRUE;
  }

  private static function fileUrl(array $remote): string {
    foreach ((array) ($remote['files'] ?? []) as $file) {
      $extension = is_array($file) ? strtolower(pathinfo((string) ($file['path'] ?? ''), PATHINFO_EXTENSION)) : '';
      if (in_array($extension, self::FILE_TYPES, TRUE)) {
        return (string) ($file['url'] ?? '');
      }
    }
    return '';
  }

  private function translations(string $file, JobInterface $job): array {
    $xliff = self::withJobId($file, (int) $job->id());
    if ($xliff === '') {
      return [];
    }
    try {
      $data = $this->formats->createInstance('xlf')->import($xliff, FALSE);
    }
    catch (\Throwable) {
      return [];
    }
    if (!is_array($data)) {
      return [];
    }
    $translations = [];
    foreach ($job->getItems() as $item) {
      $translation = $data[self::xliffItem($item)] ?? NULL;
      if (is_array($translation) && $translation !== []) {
        $translations[$item->id()] = $translation;
      }
    }
    return $translations;
  }

  private static function withJobId(string $file, int $jobId): string {
    $document = new \DOMDocument();
    $errors = libxml_use_internal_errors(TRUE);
    $loaded = trim($file) !== '' && $document->loadXML($file, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($errors);
    if (!$loaded || $document->doctype !== NULL) {
      return '';
    }
    $xpath = new \DOMXPath($document);
    $xpath->registerNamespace('x', self::XLIFF_NS);
    $fileElement = self::element($xpath, '/x:xliff/x:file', $document);
    if (!$fileElement instanceof \DOMElement) {
      return '';
    }
    $phase = self::element($xpath, "x:header/x:phase-group/x:phase[@phase-name='extraction']", $fileElement);
    if (!$phase instanceof \DOMElement) {
      $header = self::element($xpath, 'x:header', $fileElement);
      if (!$header instanceof \DOMElement) {
        $header = $document->createElementNS(self::XLIFF_NS, 'header');
        $fileElement->insertBefore($header, $fileElement->firstChild);
      }
      $group = $header->appendChild($document->createElementNS(self::XLIFF_NS, 'phase-group'));
      $phase = $group->appendChild($document->createElementNS(self::XLIFF_NS, 'phase'));
      assert($phase instanceof \DOMElement);
      $phase->setAttribute('tool-id', 'tmgmt');
      $phase->setAttribute('phase-name', 'extraction');
      $phase->setAttribute('process-name', 'extraction');
    }
    $phase->setAttribute('job-id', (string) $jobId);
    return (string) $document->saveXML();
  }

  private static function element(\DOMXPath $xpath, string $query, \DOMNode $context): ?\DOMElement {
    $nodes = $xpath->query($query, $context);
    $node = $nodes === FALSE ? NULL : $nodes->item(0);
    return $node instanceof \DOMElement ? $node : NULL;
  }

  private static function xliffItem(JobItemInterface $item): string {
    foreach ($item->getRemoteMappings() as $mapping) {
      $id = $mapping->getRemoteData(PackageSender::XLIFF_ITEM);
      if (is_scalar($id) && (string) $id !== '') {
        return (string) $id;
      }
    }
    return '';
  }

  private function reopen(JobInterface $job, array $translations): void {
    if (!$job->isActive()) {
      $job->setState(JobInterface::STATE_ACTIVE, 'DigitalTolk sent a corrected translation.');
    }
    foreach ($job->getItems() as $item) {
      if (!isset($translations[$item->id()])) {
        continue;
      }
      foreach ($this->data->filterTranslatable($item->getData()) as $key => $value) {
        if ((int) ($value['#status'] ?? 0) === TMGMT_DATA_ITEM_STATE_REVIEWED) {
          $item->updateData($key, ['#status' => TMGMT_DATA_ITEM_STATE_TRANSLATED]);
        }
      }
      if ($item->isAccepted() || $item->isNeedsReview()) {
        $item->active();
      }
    }
  }

  private function report(AdapterClient $client, string $reference, JobInterface $job, string $deliveryId): void {
    try {
      $client->imported($reference, $this->language($job), $deliveryId);
    }
    catch (AdapterException $e) {
      $this->problem($job, ['delivery_id' => $deliveryId], 'DigitalTolk does not know yet that the translation was imported. The next check tries again. @error', ['@error' => $e->getMessage()], 'warning');
      return;
    }
    $this->remember($job, $deliveryId, TRUE);
  }

  private function language(JobInterface $job): string {
    foreach ($this->mappings($job) as $mapping) {
      return (string) $mapping->getRemoteIdentifier2();
    }
    return '';
  }

  private function delivery(JobInterface $job): array {
    foreach ($this->mappings($job) as $mapping) {
      $data = $mapping->getRemoteData(self::REMOTE_DATA);
      if (is_array($data) && isset($data['delivery_id'])) {
        return [(string) $data['delivery_id'], (bool) ($data['reported'] ?? FALSE)];
      }
    }
    return [NULL, FALSE];
  }

  private function remember(JobInterface $job, string $deliveryId, bool $reported): void {
    foreach ($this->mappings($job) as $mapping) {
      $mapping->addRemoteData(self::REMOTE_DATA, ['delivery_id' => $deliveryId, 'reported' => $reported]);
      $mapping->save();
    }
  }

  private function problem(JobInterface $job, array $remote, string $message, array $variables, string $type): void {
    $problem = (string) ($remote['delivery_id'] ?? '') . "\n" . $message;
    $mappings = $this->mappings($job);
    foreach ($mappings as $mapping) {
      if ($mapping->getRemoteData(self::PROBLEM) === $problem) {
        return;
      }
    }
    $job->addMessage($message, $variables, $type);
    foreach ($mappings as $mapping) {
      $mapping->addRemoteData(self::PROBLEM, $problem);
      $mapping->save();
    }
  }

  private function mappings(JobInterface $job): array {
    return array_values(array_filter(
      $job->getRemoteMappings(),
      static fn ($mapping): bool => $mapping instanceof RemoteMappingInterface && $mapping->getJobItem() instanceof JobItemInterface,
    ));
  }

}
