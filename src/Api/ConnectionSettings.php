<?php

declare(strict_types=1);

namespace Drupal\tmgmt_digitaltolk\Api;

final class ConnectionSettings {

  public function __construct(
    public readonly string $adapterUrl,
    public readonly string $token,
    public readonly string $connectionKey,
    public readonly string $tenant = '',
    public readonly array $storageHosts = ['*.amazonaws.com'],
    public readonly bool $allowLocalHttp = FALSE,
  ) {
  }

}
