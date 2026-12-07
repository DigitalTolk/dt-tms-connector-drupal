<?php

declare(strict_types=1);

namespace Drupal\tmgmt_digitaltolk\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\tmgmt\TranslatorInterface;
use Drupal\tmgmt_digitaltolk\CallbackSignature;
use Drupal\tmgmt_digitaltolk\Connection;
use Drupal\tmgmt_digitaltolk\PackageSender;
use Drupal\tmgmt_digitaltolk\PullAfterResponse;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class CallbackController implements ContainerInjectionInterface {

  private const SEEN = 'tmgmt_digitaltolk.callback';
  private const SEEN_SECONDS = 600;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $connection,
    private readonly PackageSender $sender,
    private readonly PullAfterResponse $pulls,
    private readonly KeyValueExpirableFactoryInterface $keyValue,
    private readonly TimeInterface $time,
  ) {
  }

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('tmgmt_digitaltolk.connection'),
      $container->get('tmgmt_digitaltolk.package_sender'),
      $container->get('tmgmt_digitaltolk.pull_after_response'),
      $container->get('keyvalue.expirable'),
      $container->get('datetime.time'),
    );
  }

  public function receive(Request $request): JsonResponse {
    $translators = $this->translators();
    if ($translators === []) {
      throw new NotFoundHttpException();
    }
    $header = (string) $request->headers->get('X-DT-Signature', '');
    $body = (string) $request->getContent();
    $now = $this->time->getCurrentTime();
    $verified = [];
    foreach ($translators as $id => $translator) {
      $timestamp = CallbackSignature::verify($header, $body, $this->connection->settings($translator)->connectionKey, $now);
      if ($timestamp !== NULL) {
        $verified[$id] = $timestamp;
      }
    }
    if ($verified === []) {
      return new JsonResponse(['error' => 'invalid signature'], 403);
    }
    $signed = hash('sha256', reset($verified) . '.' . $body);
    $first = $this->keyValue->get(self::SEEN)->setWithExpireIfNotExists($signed, TRUE, self::SEEN_SECONDS);
    $event = json_decode($body, TRUE);
    $reference = is_array($event) ? (string) ($event['reference'] ?? '') : '';
    $jobs = $first && $reference !== '' ? $this->sender->jobsOf($reference) : [];
    if ($jobs !== [] && isset($verified[$jobs[0]->getTranslatorId()])) {
      $this->pulls->add($reference);
    }
    return new JsonResponse(['accepted' => TRUE], 202);
  }

  private function translators(): array {
    $translators = [];
    foreach ($this->entityTypeManager->getStorage('tmgmt_translator')->loadByProperties(['plugin' => 'digitaltolk']) as $id => $translator) {
      if ($translator instanceof TranslatorInterface && $translator->getSetting('callback') !== FALSE) {
        $translators[(string) $id] = $translator;
      }
    }
    return $translators;
  }

}
