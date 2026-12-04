<?php

declare(strict_types=1);

namespace Drupal\tmgmt_digitaltolk;

use Drupal\content_moderation\ContentModerationState;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\content_moderation\Plugin\WorkflowType\ContentModerationInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\TranslatableRevisionableStorageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\tmgmt\JobItemInterface;
use Drupal\tmgmt\TranslatorInterface;
use Drupal\workflows\WorkflowInterface;

final class ImportState {

  public const REVIEW = 'review';
  public const DRAFT = 'draft';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ?ModerationInformationInterface $moderation = NULL,
  ) {
  }

  public static function draftMode(TranslatorInterface $translator): bool {
    return $translator->getSetting('import_mode') === self::DRAFT;
  }

  public function hasWorkflow(): bool {
    if ($this->moderation === NULL) {
      return FALSE;
    }
    foreach ($this->entityTypeManager->getStorage('workflow')->loadByProperties(['type' => 'content_moderation']) as $workflow) {
      $type = $workflow->getTypePlugin();
      if ($type instanceof ContentModerationInterface && $type->getEntityTypes() !== [] && self::pendingState($workflow) !== NULL) {
        return TRUE;
      }
    }
    return FALSE;
  }

  public function plan(JobItemInterface $item, TranslatorInterface $translator): void {
    $entity = $this->entity($item);
    if ($entity === NULL) {
      return;
    }
    $existing = $this->translation($entity, $item->getJob()->getTargetLangcode());
    $hide = $translator->getSetting('hide_new_translations') !== FALSE;
    $workflow = $this->workflow($entity);
    if ($workflow !== NULL) {
      $pending = self::pendingState($workflow);
      $siteDefault = (string) $this->configFactory->get('tmgmt_content.settings')->get('default_moderation_states.' . $workflow->id());
      $state = match (TRUE) {
        self::draftMode($translator) && $pending !== NULL => $pending,
        $existing !== NULL => $siteDefault === '' ? (string) $existing->get('moderation_state')->value : '',
        $hide => $pending ?? self::unpublishedState($workflow) ?? '',
        default => '',
      };
      if ($state !== '') {
        $item->updateData(['#moderation_state'], [$state], TRUE);
      }
      return;
    }
    if (!self::hasOwnPublishedState($entity)) {
      return;
    }
    if ($existing instanceof EntityPublishedInterface) {
      $item->updateData(['#published'], [$existing->isPublished()], TRUE);
    }
    elseif ($hide) {
      $item->updateData(['#published'], [FALSE], TRUE);
    }
  }

  public function acceptDraft(JobItemInterface $item, TranslatorInterface $translator): void {
    if (!self::draftMode($translator) || !$item->isNeedsReview()) {
      return;
    }
    $entity = $this->entity($item);
    $workflow = $entity !== NULL ? $this->workflow($entity) : NULL;
    if ($workflow === NULL || self::pendingState($workflow) === NULL) {
      return;
    }
    $owner = $item->getJob()->getOwner();
    $switched = $owner instanceof AccountInterface;
    if ($switched) {
      $this->accountSwitcher->switchTo($owner);
    }
    try {
      $item->acceptTranslation();
    }
    catch (\Exception $e) {
      $item->addMessage('The draft could not be saved, so the translation waits for review. @error', ['@error' => $e->getMessage()], 'error');
    }
    finally {
      if ($switched) {
        $this->accountSwitcher->switchBack();
      }
    }
  }

  private function entity(JobItemInterface $item): ?ContentEntityInterface {
    if ($item->getPlugin() !== 'content' || !$this->entityTypeManager->hasDefinition($item->getItemType())) {
      return NULL;
    }
    $entity = $this->entityTypeManager->getStorage($item->getItemType())->load($item->getItemId());
    return $entity instanceof ContentEntityInterface ? $entity : NULL;
  }

  private function translation(ContentEntityInterface $entity, string $language): ?ContentEntityInterface {
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    if ($storage instanceof TranslatableRevisionableStorageInterface && $entity->getEntityType()->isRevisionable()) {
      $revisionId = $storage->getLatestTranslationAffectedRevisionId($entity->id(), $language);
      $revision = $revisionId !== NULL ? $storage->loadRevision($revisionId) : NULL;
      if ($revision instanceof ContentEntityInterface && !$revision->wasDefaultRevision()) {
        $entity = $revision;
      }
    }
    return $entity->hasTranslation($language) ? $entity->getTranslation($language) : NULL;
  }

  private function workflow(ContentEntityInterface $entity): ?WorkflowInterface {
    if ($this->moderation === NULL || !$this->moderation->isModeratedEntity($entity)) {
      return NULL;
    }
    return $this->moderation->getWorkflowForEntity($entity);
  }

  private static function pendingState(WorkflowInterface $workflow): ?string {
    foreach ($workflow->getTypePlugin()->getStates() as $state) {
      if ($state instanceof ContentModerationState && !$state->isPublishedState() && !$state->isDefaultRevisionState()) {
        return $state->id();
      }
    }
    return NULL;
  }

  private static function unpublishedState(WorkflowInterface $workflow): ?string {
    foreach ($workflow->getTypePlugin()->getStates() as $state) {
      if ($state instanceof ContentModerationState && !$state->isPublishedState()) {
        return $state->id();
      }
    }
    return NULL;
  }

  private static function hasOwnPublishedState(ContentEntityInterface $entity): bool {
    if (!$entity instanceof EntityPublishedInterface) {
      return FALSE;
    }
    $key = (string) $entity->getEntityType()->getKey('published');
    return $key !== '' && $entity->hasField($key) && $entity->getFieldDefinition($key)?->isTranslatable() === TRUE;
  }

}
