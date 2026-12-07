<?php

declare(strict_types=1);

namespace Drupal\tmgmt_digitaltolk\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tmgmt_digitaltolk\Api\AdapterException;
use Drupal\tmgmt_digitaltolk\PackagePuller;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

#[QueueWorker(
  id: PackagePuller::QUEUE,
  title: new TranslatableMarkup('DigitalTolk translations'),
  cron: ['time' => 60],
)]
final class PullWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  private const RETRY_SECONDS = 60;

  protected PackagePuller $puller;
  protected LoggerInterface $logger;

  public function __construct(array $configuration, $plugin_id, $plugin_definition, PackagePuller $puller, LoggerInterface $logger) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->puller = $puller;
    $this->logger = $logger;
  }

  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('tmgmt_digitaltolk.package_puller'),
      $container->get('logger.factory')->get('tmgmt_digitaltolk'),
    );
  }

  public function processItem($data): void {
    try {
      $checked = $this->puller->pull((string) $data);
    }
    catch (AdapterException $e) {
      $this->logger->warning('DigitalTolk order @reference was not checked: @error', [
        '@reference' => (string) $data,
        '@error' => $e->getMessage(),
      ]);
      return;
    }
    if (!$checked) {
      throw new DelayedRequeueException(self::RETRY_SECONDS);
    }
  }

}
