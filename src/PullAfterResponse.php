<?php

declare(strict_types=1);

namespace Drupal\tmgmt_digitaltolk;

use Drupal\Core\DestructableInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\tmgmt_digitaltolk\Api\AdapterException;
use Psr\Log\LoggerInterface;

final class PullAfterResponse implements DestructableInterface {

  private array $references = [];

  public function __construct(
    private readonly PackagePuller $puller,
    private readonly QueueFactory $queues,
    private readonly LoggerInterface $logger,
  ) {
  }

  public function add(string $reference): void {
    $this->references[$reference] = $reference;
  }

  public function destruct(): void {
    $references = $this->references;
    $this->references = [];
    foreach ($references as $reference) {
      try {
        if (!$this->puller->pull($reference)) {
          $this->queues->get(PackagePuller::QUEUE)->createItem($reference);
        }
      }
      catch (AdapterException $e) {
        $this->logger->warning('DigitalTolk order @reference was not checked after a callback: @error', [
          '@reference' => $reference,
          '@error' => $e->getMessage(),
        ]);
      }
    }
  }

}
