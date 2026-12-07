<?php

declare(strict_types=1);

namespace Drupal\Tests\tmgmt_digitaltolk\Kernel;

use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Form\FormState;
use Drupal\Tests\tmgmt\Kernel\TMGMTKernelTestBase;
use Drupal\tmgmt\Entity\Translator;
use Drupal\tmgmt\JobInterface;
use Drupal\tmgmt\TranslatorInterface;
use Drupal\tmgmt_digitaltolk\PackageSender;
use Drupal\tmgmt_digitaltolk\Plugin\tmgmt\Translator\DigitaltolkTranslator;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
final class DigitaltolkTranslatorTest extends TMGMTKernelTestBase {

  private const UPLOAD_URL = 'https://bucket.s3.eu-north-1.amazonaws.com/cms/x?sig=1';

  protected static $modules = ['file', 'tmgmt_file', 'tmgmt_digitaltolk'];

  private array $history = [];
  private MockHandler $responses;
  private TranslatorInterface $translator;

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('tmgmt_remote');
    $this->addLanguage('fr');
    $this->setSetting('tmgmt_digitaltolk', ['token' => 'pat-token', 'connection_key' => 'dtk_key']);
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

  public function testIsNotAvailableWithoutCredentials(): void {
    $this->setSetting('tmgmt_digitaltolk', []);

    $result = $this->plugin()->checkAvailable($this->translator);

    $this->assertFalse($result->getSuccess());
    $this->assertStringContainsString('settings.php', (string) $result->getReason());
    $this->assertCount(0, $this->history);
  }

  public function testIsAvailableWhenThePingAnswers(): void {
    $this->responses->append(self::success(200, self::ping()));

    $this->assertTrue($this->plugin()->checkAvailable($this->translator)->getSuccess());
    $this->assertSame('https://gw.example/api/cms/ping', (string) $this->history[0]['request']->getUri());
  }

  public function testIsNotAvailableWhenTheAdapterRefusesTheKey(): void {
    $this->responses->append(new Response(401, [], json_encode(['status' => 'fail', 'data' => ['auth' => 'wrong key']])));

    $result = $this->plugin()->checkAvailable($this->translator);

    $this->assertFalse($result->getSuccess());
    $this->assertStringContainsString('wrong key', (string) $result->getReason());
  }

  public function testRemembersTheFailedPingForOneMinute(): void {
    $this->responses->append(
      new Response(401, [], json_encode(['status' => 'fail', 'data' => ['auth' => 'wrong key']])),
      self::success(200, self::ping()),
    );

    $this->assertFalse($this->plugin()->checkAvailable($this->translator)->getSuccess());
    $second = $this->plugin()->checkAvailable($this->translator);

    $this->assertFalse($second->getSuccess());
    $this->assertStringContainsString('wrong key', (string) $second->getReason());
    $this->assertCount(1, $this->history);
    $connection = $this->container->get('tmgmt_digitaltolk.connection');
    $this->assertSame('acme-drupal', $connection->ping($this->translator, TRUE)['connection']);
    $this->assertTrue($this->plugin()->checkAvailable($this->translator)->getSuccess());
    $this->assertCount(2, $this->history);
  }

  public function testPingsOnceWithoutRetries(): void {
    $this->responses->append(new Response(503), self::success(200, self::ping()));

    $this->assertFalse($this->plugin()->checkAvailable($this->translator)->getSuccess());

    $this->assertCount(1, $this->history);
  }

  public function testOffersTheNewLanguagesWhenTheConnectionChanges(): void {
    $this->responses->append(
      self::success(200, self::ping()),
      self::success(200, ['target_languages' => ['de']] + self::ping()),
    );
    $this->assertSame(['de' => 'de', 'fr' => 'fr'], $this->translator->getSupportedTargetLanguages('en'));

    $this->container->get('tmgmt_digitaltolk.connection')->ping($this->translator, TRUE);

    $translator = Translator::load('digitaltolk');
    $this->assertSame(['de' => 'de'], $translator->getSupportedTargetLanguages('en'));
  }

  public function testOffersTheTargetLanguagesOfTheConnection(): void {
    $this->responses->append(self::success(200, self::ping()));

    $this->assertSame(['de' => 'de', 'fr' => 'fr'], $this->translator->getSupportedTargetLanguages('en'));
    $this->assertSame([], $this->translator->getSupportedTargetLanguages('de'));
    $this->assertCount(1, $this->history);
  }

  public function testSendsOneCheckoutAsOnePackage(): void {
    [$german, $french] = $this->checkout();
    $this->queueSend();

    $this->plugin()->requestTranslationMultiple([$german, $french]);

    $this->assertCount(4, $this->history);
    $this->assertStringEndsWith('/cms/ping', (string) $this->history[0]['request']->getUri());
    $start = $this->history[1]['request'];
    $this->assertSame('POST', $start->getMethod());
    $this->assertSame('https://gw.example/api/cms/packages', (string) $start->getUri());
    $started = json_decode((string) $start->getBody(), TRUE);
    $this->assertStringStartsWith('drupal-' . $german->id() . '-', $started['reference']);
    $upload = $this->history[2]['request'];
    $this->assertSame(self::UPLOAD_URL, (string) $upload->getUri());
    $this->assertSame('*', $upload->getHeaderLine('If-None-Match'));
    $this->assertSame([['path' => 'export.xlf', 'size' => strlen((string) $upload->getBody())]], $started['files']);
    $this->assertStringContainsString('job-id="' . $german->id() . '"', (string) $upload->getBody());
    $complete = $this->history[3]['request'];
    $this->assertStringEndsWith('/cms/packages/' . $started['reference'] . '/complete', (string) $complete->getUri());
    $manifest = json_decode((string) $complete->getBody(), TRUE);
    $this->assertSame('en', $manifest['source_language']);
    $this->assertSame(['de', 'fr'], $manifest['target_languages']);
    $this->assertSame('test_source:test:1', $manifest['items'][0]['id']);
    $this->assertSame(['export.xlf'], $manifest['items'][0]['files']);
    $this->assertArrayNotHasKey('due', $manifest);

    foreach (['de' => $german, 'fr' => $french] as $language => $job) {
      $job = $this->reload($job);
      $this->assertTrue($job->isActive(), $language);
      $mappings = $job->getRemoteMappings();
      $this->assertCount(1, $mappings);
      $mapping = reset($mappings);
      $this->assertSame($started['reference'], $mapping->getRemoteIdentifier1());
      $this->assertSame($language, $mapping->getRemoteIdentifier2());
      $this->assertSame((string) current($german->getItems())->id(), $mapping->getRemoteData(PackageSender::XLIFF_ITEM));
    }
  }

  public function testSendsOnePackageForEachGroupOfJobsWithTheSameItems(): void {
    [$german, $french] = $this->checkout();
    $french->addItem('test_source', 'test', '2');
    $this->queueSend();
    $this->responses->append(
      self::success(201, ['package' => ['uploads' => [self::upload()]]]),
      new Response(200),
      self::success(202, ['package' => ['state' => 'queued']]),
    );

    $this->plugin()->requestTranslationMultiple([$german, $french]);

    $this->assertCount(7, $this->history);
    $manifests = [];
    foreach ([3, 6] as $index) {
      $manifests[] = json_decode((string) $this->history[$index]['request']->getBody(), TRUE);
    }
    $this->assertSame(['de'], $manifests[0]['target_languages']);
    $this->assertSame(['test_source:test:1'], array_column($manifests[0]['items'], 'id'));
    $this->assertSame(['fr'], $manifests[1]['target_languages']);
    $this->assertSame(['test_source:test:1', 'test_source:test:2'], array_column($manifests[1]['items'], 'id'));
    $this->assertStringContainsString('job-id="' . $french->id() . '"', (string) $this->history[5]['request']->getBody());
    foreach ([$german, $french] as $job) {
      $job = $this->reload($job);
      $this->assertTrue($job->isActive());
      $mappings = $job->getRemoteMappings();
      $this->assertStringStartsWith('drupal-' . $job->id() . '-', reset($mappings)->getRemoteIdentifier1());
    }
  }

  public function testSendsTheDueDateAndTheNote(): void {
    [$german] = $this->checkout(['due' => '2026-12-20', 'note' => ' Please keep the product names. ']);
    $this->queueSend();
    $timezone = date_default_timezone_get();
    date_default_timezone_set('Europe/Stockholm');

    try {
      $this->plugin()->requestTranslation($german);
    }
    finally {
      date_default_timezone_set($timezone);
    }

    $manifest = json_decode((string) $this->history[3]['request']->getBody(), TRUE);
    $this->assertSame('2026-12-20T16:00:00Z', $manifest['due']);
    $this->assertSame('Please keep the product names.', $manifest['note']);
    $this->assertSame(['de'], $manifest['target_languages']);
  }

  public function testTheCheckoutRefusesPastDueDates(): void {
    [$german] = $this->checkout();
    $form = $this->container->get('plugin.manager.tmgmt.translator')->createUIInstance('digitaltolk')->checkoutSettingsForm([], new FormState(), $german);
    $today = date('Y-m-d', $this->container->get('datetime.time')->getRequestTime());
    foreach (['2020-01-01' => TRUE, $today => FALSE, '' => FALSE] as $due => $refused) {
      $state = new FormState();
      $element = $form['due'] + ['#parents' => ['settings', 'due'], '#value' => (string) $due];
      foreach ($element['#element_validate'] ?? [] as $callback) {
        call_user_func_array($callback, [&$element, $state, &$form]);
      }
      $this->assertSame($refused, $state->getErrors() !== [], (string) $due);
    }
  }

  public function testRejectsEveryJobWhenTheAdapterRefusesTheOrder(): void {
    [$german, $french] = $this->checkout();
    $this->responses->append(
      self::success(200, self::ping()),
      self::success(201, ['package' => ['uploads' => [['method' => 'PUT', 'url' => self::UPLOAD_URL]]]]),
      new Response(200),
      new Response(422, [], json_encode(['status' => 'fail', 'data' => ['target_languages' => 'unknown language xx']])),
    );

    $this->plugin()->requestTranslationMultiple([$german, $french]);

    foreach ([$german, $french] as $job) {
      $job = $this->reload($job);
      $this->assertTrue($job->isRejected());
      $this->assertSame([], $job->getRemoteMappings());
      $messages = array_map(static fn ($message): string => (string) $message->getMessage(), $job->getMessages());
      $this->assertStringContainsString('unknown language xx', implode("\n", $messages));
    }
  }

  public function testKeepsTheJobsWhenTheAdapterCompletedThePackageBeforeAnError(): void {
    [$german, $french] = $this->checkout();
    $this->responses->append(
      self::success(200, self::ping()),
      self::success(201, ['package' => ['uploads' => [self::upload()]]]),
      new Response(200),
      new Response(503),
      new Response(409, [], json_encode(['status' => 'fail', 'data' => ['reference' => 'already complete']])),
    );

    $this->plugin()->requestTranslationMultiple([$german, $french]);

    $this->assertCount(5, $this->history);
    foreach ([$german, $french] as $job) {
      $job = $this->reload($job);
      $this->assertTrue($job->isActive());
      $this->assertCount(1, $job->getRemoteMappings());
    }
  }

  public function testRejectsTheJobsWhenTheExportFails(): void {
    [$german, $french] = $this->checkout();
    $formats = $this->createMock(PluginManagerInterface::class);
    $formats->method('createInstance')->willThrowException(new PluginNotFoundException('xlf'));
    $this->container->set('plugin.manager.tmgmt_file.format', $formats);
    $this->container->set('tmgmt_digitaltolk.package_sender', new PackageSender(
      $this->container->get('tmgmt_digitaltolk.connection'),
      $formats,
      $this->container->get('entity_type.manager'),
      $this->container->get('datetime.time'),
    ));

    $this->plugin()->requestTranslationMultiple([$german, $french]);

    $this->assertSame([], array_filter($this->history, static fn (array $entry): bool => $entry['request']->getMethod() !== 'GET'));
    foreach ([$german, $french] as $job) {
      $this->assertTrue($this->reload($job)->isRejected());
    }
  }

  public function testAbortsTheJobsWhenDigitaltolkHasNoSuchOrder(): void {
    [$german, $french] = $this->sent();
    $notFound = json_encode(['status' => 'fail', 'data' => ['reference' => 'not found']]);
    $this->responses->append(new Response(404, [], $notFound));

    $this->assertTrue($this->plugin()->abortTranslation($this->reload($german)));

    $this->assertTrue($this->reload($german)->isAborted());
    $this->assertTrue($this->reload($french)->isAborted());
  }

  public function testCancelsTheWholeOrder(): void {
    [$german, $french] = $this->sent();
    $this->responses->append(self::success(200, ['cancelled' => TRUE]));

    $this->assertTrue($this->plugin()->abortTranslation($this->reload($german)));

    $this->assertSame('DELETE', $this->history[4]['request']->getMethod());
    $this->assertStringContainsString('/cms/packages/drupal-' . $german->id() . '-', (string) $this->history[4]['request']->getUri());
    $this->assertTrue($this->reload($german)->isAborted());
    $this->assertTrue($this->reload($french)->isAborted());
  }

  public function testKeepsTheOrderThatDigitaltolkWorksOn(): void {
    [$german, $french] = $this->sent();
    $this->responses->append(new Response(409, [], json_encode(['status' => 'fail', 'data' => ['state' => 'ordered']])));

    $this->assertFalse($this->plugin()->abortTranslation($this->reload($german)));

    $this->assertTrue($this->reload($german)->isActive());
    $this->assertTrue($this->reload($french)->isActive());
    $messages = array_map(static fn ($message): string => (string) $message->getMessage(), $this->reload($german)->getMessages());
    $this->assertStringContainsString('cannot be cancelled here', implode("\n", $messages));
  }

  private function checkout(array $settings = []): array {
    $jobs = [];
    foreach (['de', 'fr'] as $language) {
      $job = $this->createJob('en', $language, 0, ['translator' => 'digitaltolk', 'settings' => $settings]);
      $job->addItem('test_source', 'test', '1');
      $jobs[] = $job;
    }
    return $jobs;
  }

  private function sent(): array {
    $jobs = $this->checkout();
    $this->queueSend();
    $this->plugin()->requestTranslationMultiple($jobs);
    return $jobs;
  }

  private function queueSend(): void {
    $this->responses->append(
      self::success(200, self::ping()),
      self::success(201, ['package' => ['uploads' => [self::upload()]]]),
      new Response(200),
      self::success(202, ['package' => ['state' => 'queued']]),
    );
  }

  private function reload(JobInterface $job): JobInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('tmgmt_job');
    $storage->resetCache([$job->id()]);
    $job = $storage->load($job->id());
    assert($job instanceof JobInterface);
    return $job;
  }

  private function plugin(): DigitaltolkTranslator {
    $plugin = $this->container->get('plugin.manager.tmgmt.translator')->createInstance('digitaltolk');
    assert($plugin instanceof DigitaltolkTranslator);
    return $plugin;
  }

  private static function upload(): array {
    return [
      'method' => 'PUT',
      'url' => self::UPLOAD_URL,
      'headers' => ['Content-Type' => 'application/xml', 'If-None-Match' => '*'],
    ];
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
