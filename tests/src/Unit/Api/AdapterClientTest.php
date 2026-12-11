<?php

declare(strict_types=1);

namespace Drupal\Tests\tmgmt_digitaltolk\Unit\Api;

use Drupal\tmgmt_digitaltolk\Api\AdapterClient;
use Drupal\tmgmt_digitaltolk\Api\AdapterException;
use Drupal\tmgmt_digitaltolk\Api\ConnectionSettings;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class AdapterClientTest extends TestCase {
  private const UPLOAD = ['method' => 'PUT', 'url' => 'https://bucket.s3.eu-north-1.amazonaws.com/cms/x?sig=1'];

  private array $history = [];
  private array $sleeps = [];

  private function client(array $responses, ?ConnectionSettings $settings = NULL, int $maxDownloadBytes = 52428800): AdapterClient {
    $this->history = [];
    $this->sleeps = [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($this->history));
    $factory = new HttpFactory();

    return new AdapterClient(
          new Client(['handler' => $stack, 'http_errors' => FALSE]),
          $factory,
          $factory,
          $settings ?? new ConnectionSettings('https://gw.example/api/v1/tms-order-adapter/', 'pat-token', 'dtk_0123456789ab_secret'),
          function (int $seconds): void {
              $this->sleeps[] = $seconds;
          },
          $maxDownloadBytes,
      );
  }

  private static function success(int $status, array $data): Response {
    $body = json_encode(['status' => 'success', 'data' => $data]);
    return new Response($status, ['Content-Type' => 'application/json'], $body);
  }

  public function testPingSendsBothCredentials(): void {
    $client = $this->client([self::success(200, ['connection' => 'acme-drupal', 'target_languages' => ['en']])]);

    $data = $client->ping();

    self::assertSame('acme-drupal', $data['connection']);
    $request = $this->history[0]['request'];
    self::assertSame('GET', $request->getMethod());
    self::assertSame('https://gw.example/api/v1/tms-order-adapter/cms/ping', (string) $request->getUri());
    self::assertSame('Bearer pat-token', $request->getHeaderLine('Authorization'));
    self::assertSame('dtk_0123456789ab_secret', $request->getHeaderLine('X-Connection-Key'));
  }

  public function testSendsTheTenantWithEveryAdapterCallWhenSet(): void {
    $settings = new ConnectionSettings('https://gw.example/api/v1/tms-order-adapter/', 'pat-token', 'dtk_x', tenant: '0f8fad5b-d9cb-469f-a165-70867728950e');
    $client = $this->client([
      self::success(200, ['connection' => 'acme-drupal']),
      self::success(202, ['package' => ['state' => 'queued']]),
    ], $settings);

    $client->ping();
    $client->complete('send-17', []);

    self::assertCount(2, $this->history);
    self::assertSame('0f8fad5b-d9cb-469f-a165-70867728950e', $this->history[0]['request']->getHeaderLine('X-Tenant'));
    self::assertSame('0f8fad5b-d9cb-469f-a165-70867728950e', $this->history[1]['request']->getHeaderLine('X-Tenant'));
  }

  public function testSendsNoTenantWhenItIsEmpty(): void {
    $client = $this->client([self::success(200, ['connection' => 'acme-drupal'])]);

    $client->ping();

    self::assertFalse($this->history[0]['request']->hasHeader('X-Tenant'));
  }

  public function testRefusesTenantThatIsNotUuid(): void {
    $client = $this->client([self::success(200, [])], new ConnectionSettings('https://gw.example/', 'pat', 'dtk_x', tenant: '24translate'));

    try {
      $client->ping();
      self::fail('no exception');
    }
    catch (AdapterException $e) {
      self::assertStringContainsString('tenant', $e->getMessage());
      self::assertStringContainsString('UUID', $e->getMessage());
    }
    self::assertCount(0, $this->history);
  }

  public function testSendsNoTenantWithStorageRequests(): void {
    $settings = new ConnectionSettings('https://gw.example/api/v1/tms-order-adapter/', 'pat', 'dtk_x', tenant: '0f8fad5b-d9cb-469f-a165-70867728950e');
    $client = $this->client([new Response(200), new Response(200, [], '<xliff/>')], $settings);

    $client->upload(self::UPLOAD + ['headers' => ['Content-Type' => 'application/xml']], '<xliff/>');
    $client->download('https://bucket.s3.eu-north-1.amazonaws.com/out/en/export.xlf?sig=1');

    self::assertFalse($this->history[0]['request']->hasHeader('X-Tenant'));
    self::assertFalse($this->history[1]['request']->hasHeader('X-Tenant'));
  }

  public function testCompleteSendsTheManifestAsJson(): void {
    $client = $this->client([self::success(202, ['package' => ['reference' => 'send-17', 'state' => 'queued']])]);

    $package = $client->complete('send 17', ['target_languages' => ['en'], 'items' => [['id' => 'pages:2']]]);

    self::assertSame('queued', $package['state']);
    $request = $this->history[0]['request'];
    self::assertSame('POST', $request->getMethod());
    self::assertStringEndsWith('/cms/packages/send%2017/complete', (string) $request->getUri());
    self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
    self::assertSame(['target_languages' => ['en'], 'items' => [['id' => 'pages:2']]], json_decode((string) $request->getBody(), TRUE));
  }

  public function testImportedNamesTheDeliveryItImported(): void {
    $client = $this->client([self::success(200, ['imported' => TRUE]), self::success(200, ['imported' => TRUE])]);

    $client->imported('send 17', 'en', 'event 2');
    $client->imported('send-17', 'fr', '');

    self::assertStringEndsWith('/cms/packages/send%2017/languages/en/imported?delivery_id=event%202', (string) $this->history[0]['request']->getUri());
    self::assertStringEndsWith('/cms/packages/send-17/languages/fr/imported', (string) $this->history[1]['request']->getUri());
  }

  public function testRetriesBusyAnswersAndNetworkErrors(): void {
    $client = $this->client([
      new Response(503),
      new ConnectException('down', new Request('GET', 'x')),
      self::success(200, ['package' => ['state' => 'ordered']]),
    ]);

    self::assertSame('ordered', $client->status('send-17')['state']);
    self::assertCount(3, $this->history);
    self::assertSame([1, 2], $this->sleeps);
  }

  public function testGivesUpAfterThreeAttempts(): void {
    $client = $this->client([new Response(429), new Response(502), new Response(504)]);

    try {
      $client->status('send-17');
      self::fail('no exception');
    }
    catch (AdapterException $e) {
      self::assertSame(504, $e->statusCode);
    }
    self::assertCount(3, $this->history);
  }

  public function testDoesNotRetryClientError(): void {
    $body = json_encode(['status' => 'fail', 'data' => ['reference' => 'reference in use']]);
    $client = $this->client([new Response(409, [], $body)]);

    try {
      $client->startPackage('send-17', [['path' => 'export.xlf', 'size' => 10]]);
      self::fail('no exception');
    }
    catch (AdapterException $e) {
      self::assertSame(409, $e->statusCode);
      self::assertSame(['reference' => 'reference in use'], $e->data);
      self::assertStringContainsString('reference in use', $e->getMessage());
    }
    self::assertCount(1, $this->history);
  }

  public function testUploadUsesTheSignedRequestWithoutCredentials(): void {
    $client = $this->client([new Response(200)]);

    $client->upload(self::UPLOAD + ['headers' => ['Content-Type' => 'application/xml']], '<xliff/>');

    $request = $this->history[0]['request'];
    self::assertSame('PUT', $request->getMethod());
    self::assertSame('https://bucket.s3.eu-north-1.amazonaws.com/cms/x?sig=1', (string) $request->getUri());
    self::assertSame('application/xml', $request->getHeaderLine('Content-Type'));
    self::assertSame('', $request->getHeaderLine('Authorization'));
    self::assertSame('', $request->getHeaderLine('X-Connection-Key'));
    self::assertSame('<xliff/>', (string) $request->getBody());
  }

  public function testDownloadReturnsTheBody(): void {
    $client = $this->client([new Response(200, [], '<xliff/>')]);

    self::assertSame('<xliff/>', $client->download('https://bucket.s3.eu-north-1.amazonaws.com/out/en/export.xlf?sig=1'));
    self::assertSame('', $this->history[0]['request']->getHeaderLine('Authorization'));
  }

  public function testRefusesAnIncompleteSetup(): void {
    $client = $this->client([], new ConnectionSettings('https://gw.example', '', 'dtk_x'));

    $this->expectException(AdapterException::class);
    $client->ping();
  }

  public function testRefusesPlainHttpAdapterUrl(): void {
    $client = $this->client([], new ConnectionSettings('http://gw.example', 'pat', 'dtk_x'));

    $this->expectException(AdapterException::class);
    $client->ping();
  }

  public function testAllowsPlainHttpForLocalAdapter(): void {
    $client = $this->client([self::success(200, ['connection' => 'local'])], new ConnectionSettings('http://host.docker.internal:8080/', 'pat', 'dtk_x', allowLocalHttp: TRUE));

    self::assertSame('local', $client->ping()['connection']);
    self::assertSame('http://host.docker.internal:8080/cms/ping', (string) $this->history[0]['request']->getUri());
  }

  public function testDoesNotRepeatPostAfterGatewayError(): void {
    $client = $this->client([new Response(504), self::success(201, ['package' => ['reference' => 'send-17']])]);

    try {
      $client->startPackage('send-17', [['path' => 'export.xlf', 'size' => 10]]);
      self::fail('no exception');
    }
    catch (AdapterException $e) {
      self::assertSame(504, $e->statusCode);
    }
    self::assertCount(1, $this->history);
  }

  public function testRepeatsPostThatWasRateLimited(): void {
    $client = $this->client([new Response(429), self::success(202, ['package' => ['state' => 'queued']])]);

    self::assertSame('queued', $client->complete('send-17', [])['state']);
    self::assertCount(2, $this->history);
  }

  public function testRepeatsPostThatNeverReachedTheServer(): void {
    $client = $this->client([
      new ConnectException('down', new Request('POST', 'x')),
      self::success(202, ['package' => ['state' => 'queued']]),
    ]);

    self::assertSame('queued', $client->complete('send-17', [])['state']);
    self::assertCount(2, $this->history);
  }

  public function testDoesNotRepeatPostAfterAnUnclearNetworkError(): void {
    $client = $this->client([new RequestException('reset', new Request('POST', 'x')), self::success(202, [])]);

    $this->expectException(AdapterException::class);
    try {
      $client->complete('send-17', []);
    }
    finally {
      self::assertCount(1, $this->history);
    }
  }

  public function testRefusesPlainHttpUploadLink(): void {
    $client = $this->client([new Response(200)]);

    try {
      $client->upload(['method' => 'PUT', 'url' => 'http://s3.example/cms/x?sig=1'], '<xliff/>');
      self::fail('no exception');
    }
    catch (AdapterException $e) {
      self::assertStringContainsString('https', $e->getMessage());
    }
    self::assertCount(0, $this->history);
  }

  public function testRefusesPlainHttpDownloadLink(): void {
    $client = $this->client([new Response(200, [], '<xliff/>')]);

    $this->expectException(AdapterException::class);
    $client->download('http://s3.example/out/en/export.xlf?sig=1');
  }

  public function testAllowsPlainHttpLinksForLocalAdapterInDevelopment(): void {
    $client = $this->client([new Response(200, [], '<xliff/>')], new ConnectionSettings('http://host.docker.internal:9040/', 'pat', 'dtk_x', allowLocalHttp: TRUE));

    self::assertSame('<xliff/>', $client->download('http://host.docker.internal:4566/out/en/export.xlf?sig=1'));
  }

  public function testRefusesPlainHttpToLocalHostOutsideDevelopment(): void {
    $client = $this->client([self::success(200, [])], new ConnectionSettings('http://localhost:9040/', 'pat', 'dtk_x'));

    $this->expectException(AdapterException::class);
    $client->ping();
  }

  public function testRefusesLinkToHostThatIsNotAllowed(): void {
    $client = $this->client([new Response(200, [], 'secret internal data')]);

    try {
      $client->download('https://intranet.customer.example/admin');
      self::fail('no exception');
    }
    catch (AdapterException $e) {
      self::assertStringContainsString('not allowed', $e->getMessage());
    }
    self::assertCount(0, $this->history);
  }

  public function testRefusesHostThatOnlyStartsLikeStorageHost(): void {
    $client = $this->client([new Response(200, [], 'x')]);

    $this->expectException(AdapterException::class);
    $client->download('https://bucket.amazonaws.com.attacker.example/out/1');
  }

  public function testAllowsLinksToTheAdapterHostAndToExtraStorageHosts(): void {
    $settings = new ConnectionSettings('https://gw.example/api/v1/tms-order-adapter/', 'pat', 'dtk_x', storageHosts: ['files.example.org']);
    $client = $this->client([new Response(200, [], 'a'), new Response(200, [], 'b')], $settings);

    self::assertSame('a', $client->download('https://gw.example/files/1'));
    self::assertSame('b', $client->download('https://files.example.org/out/1'));
  }

  public function testRefusesAnUploadThatIsNotPut(): void {
    $client = $this->client([new Response(200)]);

    $this->expectException(AdapterException::class);
    $client->upload(['method' => 'POST', 'url' => 'https://bucket.s3.eu-north-1.amazonaws.com/cms/x?sig=1'], '<xliff/>');
  }

  public function testSendsOnlyStorageHeadersWithAnUpload(): void {
    $client = $this->client([new Response(200)]);

    $client->upload([
      'method' => 'PUT',
      'url' => 'https://bucket.s3.eu-north-1.amazonaws.com/cms/x?sig=1',
      'headers' => [
        'Content-Type' => 'application/xml',
        'x-amz-checksum-sha256' => 'abc',
        'Authorization' => 'Bearer stolen',
        'Host' => 'intranet.customer.example',
      ],
    ], '<xliff/>');

    $request = $this->history[0]['request'];
    self::assertSame('application/xml', $request->getHeaderLine('Content-Type'));
    self::assertSame('abc', $request->getHeaderLine('x-amz-checksum-sha256'));
    self::assertSame('', $request->getHeaderLine('Authorization'));
    self::assertSame('bucket.s3.eu-north-1.amazonaws.com', $request->getHeaderLine('Host'));
  }

  public function testSendsTheSignedIfNoneMatchHeaderWithAnUpload(): void {
    $client = $this->client([new Response(200)]);

    $client->upload([
      'method' => 'PUT',
      'url' => 'https://bucket.s3.eu-north-1.amazonaws.com/cms/x?sig=1',
      'headers' => [
        'Content-Type' => 'application/xml',
        'If-None-Match' => '*',
      ],
    ], '<xliff/>');

    self::assertSame('*', $this->history[0]['request']->getHeaderLine('If-None-Match'));
  }

  public function testRefusesDownloadThatIsTooLarge(): void {
    $client = $this->client([new Response(200, [], str_repeat('x', 2048))], NULL, 1024);

    $this->expectException(AdapterException::class);
    $client->download('https://bucket.s3.eu-north-1.amazonaws.com/out/en/export.xlf?sig=1');
  }

}
