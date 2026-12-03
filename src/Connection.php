<?php

declare(strict_types=1);

namespace Drupal\tmgmt_digitaltolk;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Site\Settings;
use Drupal\tmgmt\TranslatorInterface;
use Drupal\tmgmt_digitaltolk\Api\AdapterClient;
use Drupal\tmgmt_digitaltolk\Api\AdapterException;
use Drupal\tmgmt_digitaltolk\Api\ConnectionSettings;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Client\ClientInterface;

final class Connection {

  public const PING_SECONDS = 600;
  public const FAILED_PING_SECONDS = 60;
  public const DEFAULT_STORAGE_HOSTS = ['*.amazonaws.com'];

  public function __construct(
    private readonly ClientInterface $http,
    private readonly ClientInterface $pingHttp,
    private readonly CacheBackendInterface $cache,
    private readonly TimeInterface $time,
  ) {
  }

  public function settings(TranslatorInterface $translator): ConnectionSettings {
    $secrets = (array) Settings::get('tmgmt_digitaltolk', []);
    return new ConnectionSettings(
      (string) $translator->getSetting('adapter_url'),
      self::secret($secrets, 'token', 'TMGMT_DIGITALTOLK_TOKEN'),
      self::secret($secrets, 'connection_key', 'TMGMT_DIGITALTOLK_CONNECTION_KEY'),
      (string) $translator->getSetting('tenant'),
      array_merge(self::DEFAULT_STORAGE_HOSTS, (array) $translator->getSetting('storage_hosts')),
      (bool) ($secrets['allow_local_http'] ?? FALSE),
    );
  }

  public function hasCredentials(TranslatorInterface $translator): bool {
    $settings = $this->settings($translator);
    return $settings->token !== '' && $settings->connectionKey !== '';
  }

  public function client(TranslatorInterface $translator): AdapterClient {
    $factory = new HttpFactory();
    return new AdapterClient($this->http, $factory, $factory, $this->settings($translator));
  }

  private function pingClient(TranslatorInterface $translator): AdapterClient {
    $factory = new HttpFactory();
    return new AdapterClient($this->pingHttp, $factory, $factory, $this->settings($translator), attempts: 1);
  }

  public function ping(TranslatorInterface $translator, bool $fresh = FALSE): array {
    $settings = $this->settings($translator);
    $identity = [$settings->adapterUrl, $settings->tenant, $settings->token, $settings->connectionKey];
    $cid = 'tmgmt_digitaltolk:ping:' . hash('sha256', implode("\n", $identity));
    $previous = $this->cache->get($cid, TRUE);
    $cached = $fresh || ($previous && !$previous->valid) ? FALSE : $previous;
    if ($cached && isset($cached->data['error'])) {
      throw new AdapterException($cached->data['error'], $cached->data['status']);
    }
    if ($cached) {
      return $cached->data['ping'];
    }
    try {
      $data = $this->pingClient($translator)->ping();
    }
    catch (AdapterException $e) {
      $error = ['error' => $e->getMessage(), 'status' => $e->statusCode];
      $this->cache->set($cid, $error, $this->time->getRequestTime() + self::FAILED_PING_SECONDS);
      throw $e;
    }
    $this->cache->set($cid, ['ping' => $data], $this->time->getRequestTime() + self::PING_SECONDS);
    if (self::languages($data) !== self::languages($previous ? (array) ($previous->data['ping'] ?? []) : [])) {
      $translator->clearLanguageCache();
    }
    return $data;
  }

  private static function languages(array $ping): array {
    $targets = array_map('strval', (array) ($ping['target_languages'] ?? []));
    sort($targets);
    return [(string) ($ping['source_language'] ?? ''), $targets];
  }

  private static function secret(array $secrets, string $key, string $environment): string {
    $value = (string) ($secrets[$key] ?? '');
    return $value !== '' ? $value : (string) getenv($environment);
  }

}
