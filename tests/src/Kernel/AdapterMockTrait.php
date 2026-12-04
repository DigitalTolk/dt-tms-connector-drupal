<?php

declare(strict_types=1);

namespace Drupal\Tests\tmgmt_digitaltolk\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\tmgmt\Entity\Translator;
use Drupal\tmgmt\JobInterface;
use Drupal\tmgmt\TranslatorInterface;
use Drupal\tmgmt_digitaltolk\PackagePuller;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

trait AdapterMockTrait {

  private array $history = [];
  private MockHandler $responses;
  private TranslatorInterface $translator;
  private int $now = 1796000000;
  private bool $pinged = FALSE;

  private function setUpAdapter(): void {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(fn (): int => $this->now);
    $time->method('getRequestTime')->willReturnCallback(fn (): int => $this->now);
    $this->container->set('datetime.time', $time);
    $this->responses = new MockHandler();
    $stack = HandlerStack::create($this->responses);
    $stack->push(Middleware::history($this->history));
    $client = new Client(['handler' => $stack, 'http_errors' => FALSE]);
    $this->container->set('tmgmt_digitaltolk.http_client', $client);
    $this->container->set('tmgmt_digitaltolk.ping_http_client', $client);
    $this->translator = Translator::create([
      'name' => 'digitaltolk',
      'label' => 'DigitalTolk',
      'plugin' => 'digitaltolk',
      'remote_languages_mappings' => [],
      'settings' => ['adapter_url' => 'https://gw.example/api/', 'tenant' => '', 'storage_hosts' => []],
    ]);
    $this->translator->save();
  }

  private function sendJobs(array $jobs): array {
    if (!$this->pinged) {
      $this->responses->append(self::success(200, self::ping()));
      $this->pinged = TRUE;
    }
    $this->responses->append(
      self::success(201, ['package' => ['uploads' => [['method' => 'PUT', 'url' => self::STORAGE . 'upload?sig=1']]]]),
      new Response(200),
      self::success(202, ['package' => ['state' => 'queued']]),
    );
    $this->container->get('plugin.manager.tmgmt.translator')->createInstance('digitaltolk')->requestTranslationMultiple($jobs);
    $this->now++;
    $start = count($this->history) - 3;
    $reference = json_decode((string) $this->history[$start]['request']->getBody(), TRUE)['reference'];
    $xliff = (string) $this->history[$start + 1]['request']->getBody();
    return [$reference, $xliff];
  }

  private function queueReady(string $reference, string $language, string $deliveryId, string $file): void {
    $this->responses->append(
      $this->packageStatus($reference, [self::ready($language, $deliveryId, $language . '.xlf')]),
      new Response(200, [], $file),
      self::success(200, ['imported' => TRUE]),
    );
  }

  private function packageStatus(string $reference, array $languages): Response {
    return self::success(200, [
      'package' => ['reference' => $reference, 'state' => 'in_progress', 'languages' => $languages],
    ]);
  }

  private static function ready(string $language, string $deliveryId, string $path): array {
    return [
      'language' => $language,
      'state' => 'ready',
      'delivery_id' => $deliveryId,
      'files' => [['path' => 'export.xlf', 'url' => self::STORAGE . $path]],
    ];
  }

  private static function translated(string $xliff, string $language, string $prefix): string {
    $document = new \DOMDocument();
    $document->loadXML($xliff);
    $xpath = new \DOMXPath($document);
    $xpath->registerNamespace('x', self::XLIFF_NS);
    $file = $xpath->query('//x:file')->item(0);
    assert($file instanceof \DOMElement);
    $file->setAttribute('target-language', $language);
    foreach ($xpath->query('//x:trans-unit') as $unit) {
      $source = $xpath->query('x:source', $unit)->item(0);
      $target = $xpath->query('x:target', $unit)->item(0);
      $target->textContent = '';
      $target->appendChild($document->createTextNode('PREFIX'));
      foreach ($source->childNodes as $child) {
        $target->appendChild($child->cloneNode(TRUE));
      }
    }
    return str_replace('PREFIX', $prefix, (string) $document->saveXML());
  }

  private function requestsAfter(int $offset): array {
    return array_map(
      static fn (array $entry): string => $entry['request']->getMethod() . ' ' . $entry['request']->getUri(),
      array_slice($this->history, $offset),
    );
  }

  private function reload(JobInterface $job): JobInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('tmgmt_job');
    $storage->resetCache([$job->id()]);
    $job = $storage->load($job->id());
    assert($job instanceof JobInterface);
    return $job;
  }

  private function puller(): PackagePuller {
    return $this->container->get('tmgmt_digitaltolk.package_puller');
  }

  private static function ping(): array {
    return [
      'connection' => 'acme-drupal',
      'cms_type' => 'drupal',
      'customer_id' => 1,
      'source_language' => 'en',
      'target_languages' => ['de', 'fr'],
    ];
  }

  private static function success(int $status, array $data): Response {
    $body = json_encode(['status' => 'success', 'data' => $data]);
    return new Response($status, ['Content-Type' => 'application/json'], $body);
  }

}
