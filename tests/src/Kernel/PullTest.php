<?php

declare(strict_types=1);

namespace Drupal\Tests\tmgmt_digitaltolk\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Tests\tmgmt\Kernel\TMGMTKernelTestBase;
use Drupal\tmgmt\Entity\Translator;
use Drupal\tmgmt\JobInterface;
use Drupal\tmgmt\JobItemInterface;
use Drupal\tmgmt\TranslatorInterface;
use Drupal\tmgmt_digitaltolk\PackagePuller;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as SiteResponse;
use Symfony\Component\HttpKernel\TerminableInterface;

#[RunTestsInSeparateProcesses]
final class PullTest extends TMGMTKernelTestBase {

  private const STORAGE = 'https://bucket.s3.eu-north-1.amazonaws.com/cms/';
  private const SOURCE_TEXT = 'Text for job item with type test and id 1.';
  private const XLIFF_NS = 'urn:oasis:names:tc:xliff:document:1.2';

  protected static $modules = ['file', 'tmgmt_file', 'tmgmt_digitaltolk'];

  private array $history = [];
  private MockHandler $responses;
  private TranslatorInterface $translator;
  private int $now = 1796000000;
  private bool $pinged = FALSE;

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('tmgmt_remote');
    $this->addLanguage('fr');
    $this->setSetting('tmgmt_digitaltolk', ['token' => 'pat-token', 'connection_key' => 'dtk_key']);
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

  public function testImportsEachReadyLanguageAndReportsIt(): void {
    [$german, $french, $reference, $xliff] = $this->sent();
    $this->responses->append(
      $this->packageStatus($reference, [
        self::ready('de', 'd-1', 'de.xlf'),
        self::ready('fr', 'f-1', 'fr.xlf'),
      ]),
      new Response(200, [], self::translated($xliff, 'de', '[de] ')),
      self::success(200, ['imported' => TRUE]),
      new Response(200, [], self::withoutHeader(self::translated($xliff, 'fr', '[fr] '))),
      self::success(200, ['imported' => TRUE]),
    );

    $this->puller()->pull($reference);

    $requests = $this->requestsAfter(4);
    $this->assertSame([
      'GET https://gw.example/api/cms/packages/' . $reference,
      'GET ' . self::STORAGE . 'de.xlf',
      'POST https://gw.example/api/cms/packages/' . $reference . '/languages/de/imported?delivery_id=d-1',
      'GET ' . self::STORAGE . 'fr.xlf',
      'POST https://gw.example/api/cms/packages/' . $reference . '/languages/fr/imported?delivery_id=f-1',
    ], $requests);
    foreach (['[de] ' => $german, '[fr] ' => $french] as $prefix => $job) {
      $item = $this->item($job);
      $this->assertTrue($item->isNeedsReview());
      $this->assertSame($prefix . self::SOURCE_TEXT, self::translation($item));
      $this->assertTrue($this->reload($job)->isActive());
    }
  }

  public function testImportsTheSameDeliveryOnce(): void {
    [$german, , $reference, $xliff] = $this->sent();
    $this->queueReady($reference, 'de', 'd-1', self::translated($xliff, 'de', '[de] '));
    $this->puller()->pull($reference);
    $this->responses->append($this->packageStatus($reference, [self::ready('de', 'd-1', 'de.xlf')]));

    $this->puller()->pull($reference);

    $this->assertSame(['GET https://gw.example/api/cms/packages/' . $reference], $this->requestsAfter(7));
    $this->assertTrue($this->item($german)->isNeedsReview());
  }

  public function testImportsTheCorrectionAfterTheEditorAcceptedTheFirstDelivery(): void {
    [$german, , $reference, $xliff] = $this->sent();
    $this->queueReady($reference, 'de', 'd-1', self::translated($xliff, 'de', '[de] '));
    $this->puller()->pull($reference);
    $item = $this->item($german);
    $item->updateData(['dummy', 'deep_nesting'], ['#status' => TMGMT_DATA_ITEM_STATE_REVIEWED]);
    $item->save();
    $this->assertTrue($item->acceptTranslation());
    $this->assertTrue($this->reload($german)->isFinished());

    $this->queueReady($reference, 'de', 'd-2', self::translated($xliff, 'de', '[de, corrected] '));
    $this->puller()->pull($reference);

    $this->assertTrue($this->reload($german)->isActive());
    $item = $this->item($german);
    $this->assertTrue($item->isNeedsReview());
    $this->assertSame('[de, corrected] ' . self::SOURCE_TEXT, self::translation($item));
    $this->assertStringEndsWith('/languages/de/imported?delivery_id=d-2', $this->requestsAfter(7)[2]);
  }

  public function testAbortsTheJobsThatDigitaltolkCancelledOrFailed(): void {
    [$german, $french, $reference] = $this->sent();
    $this->responses->append($this->packageStatus($reference, [
      ['language' => 'de', 'state' => 'cancelled', 'error' => 'The customer withdrew the order.'],
      ['language' => 'fr', 'state' => 'failed', 'error' => 'No translator for this text.'],
    ]));

    $this->puller()->pull($reference);

    foreach (['withdrew the order' => $german, 'No translator' => $french] as $reason => $job) {
      $job = $this->reload($job);
      $this->assertTrue($job->isAborted());
      $this->assertStringContainsString($reason, $this->messages($job));
    }
  }

  public function testKeepsWaitingWhileDigitaltolkTranslates(): void {
    [$german, $french, $reference] = $this->sent();
    $this->responses->append($this->packageStatus($reference, [
      ['language' => 'de', 'state' => 'in_translation'],
      ['language' => 'fr', 'state' => 'waiting'],
    ]));

    $this->puller()->pull($reference);

    $this->assertCount(1, $this->requestsAfter(4));
    foreach ([$german, $french] as $job) {
      $this->assertTrue($this->reload($job)->isActive());
      $this->assertTrue($this->item($job)->isActive());
    }
  }

  public function testTriesAgainWhenTheDownloadLinkExpired(): void {
    [$german, , $reference, $xliff] = $this->sent();
    $this->responses->append(
      $this->packageStatus($reference, [self::ready('de', 'd-1', 'de.xlf')]),
      new Response(403, [], '<Error><Code>AccessDenied</Code><Message>Request has expired</Message></Error>'),
    );
    $this->puller()->pull($reference);

    $this->assertCount(2, $this->requestsAfter(4));
    $this->assertTrue($this->item($german)->isActive());
    $this->assertStringContainsString('could not be downloaded', $this->messages($this->reload($german)));

    $this->queueReady($reference, 'de', 'd-1', self::translated($xliff, 'de', '[de] '));
    $this->puller()->pull($reference);

    $this->assertTrue($this->item($german)->isNeedsReview());
  }

  public function testTriesAgainWhenTheFileDoesNotImport(): void {
    [$german, , $reference, $xliff] = $this->sent();
    $this->responses->append(
      $this->packageStatus($reference, [self::ready('de', 'd-1', 'de.xlf')]),
      new Response(200, [], '<xliff version="1.2"><file><body><trans-unit'),
    );
    $this->puller()->pull($reference);

    $this->assertCount(2, $this->requestsAfter(4));
    $this->assertTrue($this->item($german)->isActive());
    $this->assertStringContainsString('did not import', $this->messages($this->reload($german)));

    $this->queueReady($reference, 'de', 'd-1', self::translated($xliff, 'de', '[de] '));
    $this->puller()->pull($reference);

    $this->assertTrue($this->item($german)->isNeedsReview());
  }

  public function testRefusesFilesWithDocumentTypeDeclarations(): void {
    [$german, , $reference, $xliff] = $this->sent();
    $doctype = '<!DOCTYPE xliff [<!ENTITY x "[de] ">]>';
    $file = preg_replace('/^(<\?xml[^>]*>)/', '$1' . $doctype, self::translated($xliff, 'de', '&x;'));
    $this->responses->append(
      $this->packageStatus($reference, [self::ready('de', 'd-1', 'de.xlf')]),
      new Response(200, [], (string) $file),
    );

    $this->puller()->pull($reference);

    $this->assertTrue($this->item($german)->isActive());
    $this->assertCount(2, $this->requestsAfter(4));
  }

  public function testTriesAgainWhenTheFileMissesAnItem(): void {
    [$german, , $reference, $xliff] = $this->sent(['1', '2']);
    $items = array_values($this->reload($german)->getItems());
    $partial = self::withoutItem(self::translated($xliff, 'de', '[de] '), (string) $items[1]->id());
    $this->responses->append(
      $this->packageStatus($reference, [self::ready('de', 'd-1', 'de.xlf')]),
      new Response(200, [], $partial),
    );

    $this->puller()->pull($reference);

    $this->assertCount(2, $this->requestsAfter(4));
    $this->assertStringContainsString('did not import', $this->messages($this->reload($german)));
    foreach ($this->reload($german)->getItems() as $item) {
      $this->assertTrue($item->isActive());
    }
  }

  public function testReportsTheImportOnTheNextPullWhenTheReportFailed(): void {
    [$german, , $reference, $xliff] = $this->sent();
    $this->responses->append(
      $this->packageStatus($reference, [self::ready('de', 'd-1', 'de.xlf')]),
      new Response(200, [], self::translated($xliff, 'de', '[de] ')),
      new Response(500),
    );
    $this->puller()->pull($reference);
    $this->assertTrue($this->item($german)->isNeedsReview());

    $this->responses->append(
      $this->packageStatus($reference, [self::ready('de', 'd-1', 'de.xlf')]),
      self::success(200, ['imported' => TRUE]),
    );
    $this->puller()->pull($reference);

    $requests = $this->requestsAfter(7);
    $this->assertCount(2, $requests);
    $this->assertStringEndsWith('/languages/de/imported?delivery_id=d-1', $requests[1]);
  }

  public function testCronQueuesTheOpenOrdersOncePerInterval(): void {
    [, , $reference] = $this->sent();
    [$closedGerman, $closedFrench] = $this->sent();
    $closedGerman->aborted();
    $closedFrench->aborted();
    $queue = $this->container->get('queue')->get(PackagePuller::QUEUE);

    $this->cron();
    $this->assertSame(1, $queue->numberOfItems());
    $this->now += 14 * 60;
    $this->cron();
    $this->assertSame(1, $queue->numberOfItems());
    $this->now += 60;
    $this->cron();
    $this->assertSame(2, $queue->numberOfItems());

    $claimed = $queue->claimItem();
    $this->assertIsObject($claimed);
    $this->assertSame($reference, $claimed->data);
  }

  public function testCronKeepsCheckingFinishedOrdersForThirtyDays(): void {
    [$german, $french, $reference] = $this->sent();
    $german->setState(JobInterface::STATE_FINISHED);
    $french->setState(JobInterface::STATE_FINISHED);
    $queue = $this->container->get('queue')->get(PackagePuller::QUEUE);

    $this->cron();
    $claimed = $queue->claimItem();
    $this->assertIsObject($claimed);
    $this->assertSame($reference, $claimed->data);
    $queue->deleteItem($claimed);

    $this->now += 31 * 86400;
    $this->cron();
    $this->assertSame(0, $queue->numberOfItems());
  }

  public function testCronUsesThePollIntervalOfTheProvider(): void {
    $this->translator->setSetting('poll_interval', 60);
    $this->translator->save();
    $this->sent();
    $queue = $this->container->get('queue')->get(PackagePuller::QUEUE);

    $this->cron();
    $this->now += 59 * 60;
    $this->cron();
    $this->assertSame(1, $queue->numberOfItems());
    $this->now += 60;
    $this->cron();
    $this->assertSame(2, $queue->numberOfItems());
  }

  public function testTheQueueWorkerPullsTheOrder(): void {
    [$german, , $reference, $xliff] = $this->sent();
    $this->queueReady($reference, 'de', 'd-1', self::translated($xliff, 'de', '[de] '));

    $this->container->get('plugin.manager.queue_worker')->createInstance(PackagePuller::QUEUE)->processItem($reference);

    $this->assertTrue($this->item($german)->isNeedsReview());
  }

  public function testTheQueueWorkerKeepsGoingWhenTheAdapterFails(): void {
    [$german, , $reference] = $this->sent();
    $notFound = json_encode(['status' => 'fail', 'data' => ['reference' => 'not found']]);
    $this->responses->append(new Response(404, [], $notFound));

    $this->container->get('plugin.manager.queue_worker')->createInstance(PackagePuller::QUEUE)->processItem($reference);

    $this->assertTrue($this->item($german)->isActive());
  }

  public function testTheFetchButtonPullsTheOrderAtOnce(): void {
    [$german, , $reference, $xliff] = $this->sent();
    $this->queueReady($reference, 'de', 'd-1', self::translated($xliff, 'de', '[de] '));

    $this->pressFetch($german);

    $this->assertTrue($this->item($german)->isNeedsReview());
    $messages = $this->container->get('messenger')->all();
    $this->assertStringContainsString($reference, (string) ($messages['status'][0] ?? ''));
  }

  public function testTheFetchButtonShowsTheAdapterError(): void {
    [$german] = $this->sent();
    $this->responses->append(new Response(401, [], json_encode(['status' => 'fail', 'data' => ['auth' => 'wrong key']])));

    $this->pressFetch($german);

    $messages = $this->container->get('messenger')->all();
    $this->assertStringContainsString('wrong key', (string) ($messages['error'][0] ?? ''));
  }

  public function testTheFetchButtonWarnsWhenTheOrderIsBeingChecked(): void {
    [$german, , $reference] = $this->sent();
    $this->container->set('lock', new DatabaseLockBackend($this->container->get('database')));
    $other = new DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($other->acquire('tmgmt_digitaltolk_pull:' . $reference));

    $this->pressFetch($german);

    $this->assertCount(0, $this->requestsAfter(4));
    $messages = $this->container->get('messenger')->all();
    $this->assertArrayNotHasKey('status', $messages);
    $this->assertStringContainsString('already running', (string) ($messages['warning'][0] ?? ''));
    $other->releaseAll();
  }

  public function testOffersTheFetchButtonOnlyForOpenOrFinishedJobs(): void {
    [$german, $french] = $this->sent();
    $french->aborted();

    $this->assertArrayHasKey('fetch', $this->checkoutInfo($german));
    $this->assertArrayNotHasKey('fetch', $this->checkoutInfo($french));
    $this->assertSame([], $this->checkoutInfo($this->createJob('en', 'de', 0, ['translator' => 'digitaltolk'])));
  }

  public function testTheCallbackPullsTheOrderAfterTheAnswer(): void {
    [$german, , $reference, $xliff] = $this->sent();
    $this->queueReady($reference, 'de', 'd-1', self::translated($xliff, 'de', '[de] '));
    $body = self::event($reference);

    $response = $this->postCallback($body, self::sign($body, $this->now));

    $this->assertSame(202, $response->getStatusCode());
    $this->assertTrue($this->item($german)->isNeedsReview());
    $this->assertCount(3, $this->requestsAfter(4));
  }

  public function testTheCallbackAcceptsAnyOfSeveralSignatures(): void {
    [$german, , $reference, $xliff] = $this->sent();
    $this->queueReady($reference, 'de', 'd-1', self::translated($xliff, 'de', '[de] '));
    $body = self::event($reference);
    $header = self::sign($body, $this->now, 'old-key') . ',' . explode(',', self::sign($body, $this->now))[1];

    $this->assertSame(202, $this->postCallback($body, $header)->getStatusCode());
    $this->assertTrue($this->item($german)->isNeedsReview());
  }

  public function testTheCallbackRefusesWrongSignatures(): void {
    [$german, , $reference] = $this->sent();
    $body = self::event($reference);

    $this->assertSame(403, $this->postCallback($body, self::sign($body, $this->now, 'wrong-key'))->getStatusCode());
    $this->assertSame(403, $this->postCallback($body, '')->getStatusCode());
    $this->assertSame(403, $this->postCallback($body . ' ', self::sign($body, $this->now))->getStatusCode());
    $this->assertSame(403, $this->postCallback($body, 't=' . $this->now)->getStatusCode());

    $this->assertCount(0, $this->requestsAfter(4));
    $this->assertTrue($this->item($german)->isActive());
  }

  public function testTheCallbackRefusesAnOldOrFutureTimestamp(): void {
    [, , $reference] = $this->sent();
    $body = self::event($reference);

    $this->assertSame(403, $this->postCallback($body, self::sign($body, $this->now - 301))->getStatusCode());
    $this->assertSame(403, $this->postCallback($body, self::sign($body, $this->now + 61))->getStatusCode());
    $this->assertCount(0, $this->requestsAfter(4));
  }

  public function testTheCallbackIgnoresRepeatedSignatures(): void {
    [$german, , $reference, $xliff] = $this->sent();
    $this->queueReady($reference, 'de', 'd-1', self::translated($xliff, 'de', '[de] '));
    $body = self::event($reference);
    $header = self::sign($body, $this->now);
    $this->postCallback($body, $header);

    $this->assertSame(202, $this->postCallback($body, $header)->getStatusCode());
    [$timestamp, $signature] = explode(',', $header);
    $variant = ' ' . $timestamp . ', v1=' . strtoupper(substr($signature, 3)) . ',v1=00,';
    $this->assertSame(202, $this->postCallback($body, $variant)->getStatusCode());
    $this->assertCount(3, $this->requestsAfter(4));
    $this->assertTrue($this->item($german)->isNeedsReview());
  }

  public function testTheCallbackQueuesTheOrderWhenCronChecksItAtThatMoment(): void {
    [, , $reference] = $this->sent();
    $this->container->set('lock', new DatabaseLockBackend($this->container->get('database')));
    $other = new DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($other->acquire('tmgmt_digitaltolk_pull:' . $reference));
    $body = self::event($reference);

    $this->assertSame(202, $this->postCallback($body, self::sign($body, $this->now))->getStatusCode());

    $this->assertCount(0, $this->requestsAfter(4));
    $claimed = $this->container->get('queue')->get(PackagePuller::QUEUE)->claimItem();
    $this->assertIsObject($claimed);
    $this->assertSame($reference, $claimed->data);
    $other->releaseAll();
  }

  public function testTheCallbackAnswersAcceptedForAnUnknownOrder(): void {
    $this->sent();
    $body = self::event('drupal-999-1');

    $this->assertSame(202, $this->postCallback($body, self::sign($body, $this->now))->getStatusCode());
    $this->assertCount(0, $this->requestsAfter(4));
  }

  public function testTheCallbackOfAnotherProviderDoesNotPullTheOrder(): void {
    [, , $reference] = $this->sent();
    Translator::create([
      'name' => 'digitaltolk_other',
      'label' => 'DigitalTolk other',
      'plugin' => 'digitaltolk',
      'remote_languages_mappings' => [],
      'settings' => ['adapter_url' => 'https://gw.example/api/', 'connection_key' => 'other-key'],
    ])->save();
    $this->setSetting('tmgmt_digitaltolk', ['token' => 'pat-token']);
    $this->translator->setSetting('connection_key', 'dtk_key');
    $this->translator->save();
    $body = self::event($reference);

    $this->assertSame(202, $this->postCallback($body, self::sign($body, $this->now, 'other-key'))->getStatusCode());
    $this->assertCount(0, $this->requestsAfter(4));
  }

  public function testTheCallbackIsGoneWhenNoProviderAcceptsIt(): void {
    [, , $reference] = $this->sent();
    $this->translator->setSetting('callback', FALSE);
    $this->translator->save();
    $body = self::event($reference);

    $this->assertSame(404, $this->postCallback($body, self::sign($body, $this->now))->getStatusCode());
    $this->assertCount(0, $this->requestsAfter(4));
  }

  private function postCallback(string $body, string $signature): SiteResponse {
    $this->container->get('router.builder')->rebuild();
    $request = Request::create('/tmgmt-digitaltolk/callback', 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/json',
      'HTTP_X_DT_SIGNATURE' => $signature,
    ], $body);
    $response = $this->container->get('http_kernel')->handle($request);
    $kernel = $this->container->get('kernel');
    assert($kernel instanceof TerminableInterface);
    $kernel->terminate($request, $response);
    return $response;
  }

  private static function event(string $reference): string {
    return (string) json_encode([
      'event' => 'translation.ready',
      'reference' => $reference,
      'language' => 'de',
      'sent_at' => '2026-12-04T10:00:00Z',
    ]);
  }

  private static function sign(string $body, int $timestamp, string $key = 'dtk_key'): string {
    return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, hash('sha256', $key, TRUE));
  }

  private function sent(array $itemIds = ['1']): array {
    $jobs = [];
    foreach (['de', 'fr'] as $language) {
      $job = $this->createJob('en', $language, 0, ['translator' => 'digitaltolk']);
      foreach ($itemIds as $itemId) {
        $job->addItem('test_source', 'test', $itemId);
      }
      $jobs[] = $job;
    }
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
    return [$this->reload($jobs[0]), $this->reload($jobs[1]), $reference, $xliff];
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

  private static function withoutItem(string $xliff, string $itemId): string {
    $document = new \DOMDocument();
    $document->loadXML($xliff);
    $xpath = new \DOMXPath($document);
    $xpath->registerNamespace('x', self::XLIFF_NS);
    foreach (iterator_to_array($xpath->query('//x:trans-unit')) as $unit) {
      assert($unit instanceof \DOMElement);
      if (str_starts_with($unit->getAttribute('id'), $itemId . '][')) {
        $unit->parentNode?->removeChild($unit);
      }
    }
    return (string) $document->saveXML();
  }

  private static function withoutHeader(string $xliff): string {
    return (string) preg_replace('#<header>.*?</header>#s', '', $xliff);
  }

  private static function translation(JobItemInterface $item): string {
    return (string) ($item->getData(['dummy', 'deep_nesting'])['#translation']['#text'] ?? '');
  }

  private function requestsAfter(int $offset): array {
    return array_map(
      static fn (array $entry): string => $entry['request']->getMethod() . ' ' . $entry['request']->getUri(),
      array_slice($this->history, $offset),
    );
  }

  private function item(JobInterface $job): JobItemInterface {
    $items = $this->reload($job)->getItems();
    $item = reset($items);
    assert($item instanceof JobItemInterface);
    $storage = $this->container->get('entity_type.manager')->getStorage('tmgmt_job_item');
    $storage->resetCache([$item->id()]);
    $item = $storage->load($item->id());
    assert($item instanceof JobItemInterface);
    return $item;
  }

  private function messages(JobInterface $job): string {
    return implode("\n", array_map(static fn ($message): string => (string) $message->getMessage(), $job->getMessages()));
  }

  private function reload(JobInterface $job): JobInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('tmgmt_job');
    $storage->resetCache([$job->id()]);
    $job = $storage->load($job->id());
    assert($job instanceof JobInterface);
    return $job;
  }

  private function checkoutInfo(JobInterface $job): array {
    return $this->container->get('plugin.manager.tmgmt.translator')->createUIInstance('digitaltolk')->checkoutInfo($this->reload($job));
  }

  private function pressFetch(JobInterface $job): void {
    $button = $this->checkoutInfo($job)['fetch'];
    $this->assertSame([], $button['#limit_validation_errors']);
    $form_object = $this->container->get('entity_type.manager')->getFormObject('tmgmt_job', 'edit');
    $form_object->setEntity($this->reload($job));
    $form = [];
    $form_state = (new FormState())->setFormObject($form_object);
    foreach ($button['#submit'] as $submit) {
      $submit($form, $form_state);
    }
  }

  private function puller(): PackagePuller {
    return $this->container->get('tmgmt_digitaltolk.package_puller');
  }

  private function cron(): void {
    $this->container->get('module_handler')->invoke('tmgmt_digitaltolk', 'cron');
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
