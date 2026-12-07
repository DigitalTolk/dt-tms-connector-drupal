<?php

declare(strict_types=1);

namespace Drupal\Tests\tmgmt_digitaltolk\Kernel;

use Drupal\Core\Entity\TranslatableRevisionableStorageInterface;
use Drupal\content_moderation\Plugin\WorkflowType\ContentModerationInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\tmgmt\Kernel\TMGMTKernelTestBase;
use Drupal\tmgmt\JobInterface;
use Drupal\tmgmt\JobItemInterface;
use Drupal\tmgmt\TranslatorInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
final class DraftTest extends TMGMTKernelTestBase {

  use AdapterMockTrait;
  use ContentModerationTestTrait;

  private const STORAGE = 'https://bucket.s3.eu-north-1.amazonaws.com/cms/';
  private const XLIFF_NS = 'urn:oasis:names:tc:xliff:document:1.2';
  private const MODERATED = 'page';
  private const PUBLISHABLE = 'article';

  protected static $modules = [
    'file',
    'filter',
    'node',
    'tmgmt_file',
    'tmgmt_content',
    'content_translation',
    'workflows',
    'content_moderation',
    'tmgmt_digitaltolk',
    'tmgmt_digitaltolk_test',
  ];

  private UserInterface $editor;
  private UserInterface $author;

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('tmgmt_remote');
    $this->installEntitySchema('content_moderation_state');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['content_moderation', 'filter', 'node']);
    $this->addLanguage('fr');
    $workflow = $this->createEditorialWorkflow();
    $moderation = $workflow->getTypePlugin();
    assert($moderation instanceof ContentModerationInterface);
    foreach ([self::MODERATED, self::PUBLISHABLE] as $type) {
      NodeType::create(['type' => $type, 'name' => $type])->save();
      $this->container->get('content_translation.manager')->setEnabled('node', $type, TRUE);
    }
    $moderation->addEntityTypeAndBundle('node', self::MODERATED);
    $workflow->save();
    $this->editor = User::create(['name' => 'editor']);
    $this->editor->save();
    $this->author = User::create(['name' => 'author']);
    $this->author->save();
    $this->setSetting('tmgmt_digitaltolk', ['token' => 'pat-token', 'connection_key' => 'dtk_key']);
    $this->setUpAdapter();
  }

  public function testHidesNewTranslationsUntilTheEditorPublishesThem(): void {
    $page = $this->page(self::PUBLISHABLE);

    $item = $this->deliver($page);

    $this->assertTrue($item->isNeedsReview());
    $this->assertSame([FALSE], $item->getData(['#published']));
    $this->assertTrue($item->acceptTranslation());
    $german = $this->latest($page, 'de');
    $this->assertSame('[de] Opening hours', $german->label());
    $this->assertFalse($german->isPublished());
    $this->assertTrue($this->latest($page, 'en')->isPublished());
  }

  public function testKeepsAnExistingTranslationPublished(): void {
    $page = $this->page(self::PUBLISHABLE);
    $page->addTranslation('de', ['title' => 'Öffnungszeiten'])->save();

    $item = $this->deliver($page);

    $this->assertSame([TRUE], $item->getData(['#published']));
    $this->assertTrue($item->acceptTranslation());
    $german = $this->latest($page, 'de');
    $this->assertSame('[de] Opening hours', $german->label());
    $this->assertTrue($german->isPublished());
  }

  public function testLeavesTheStateToTmgmtWhenHidingIsOff(): void {
    $page = $this->page(self::PUBLISHABLE);

    $item = $this->deliver($page, ['hide_new_translations' => FALSE]);

    $this->assertNull($item->getData(['#published']));
    $this->assertTrue($item->acceptTranslation());
    $this->assertTrue($this->latest($page, 'de')->isPublished());
  }

  public function testSavesNewModeratedTranslationsAsDrafts(): void {
    $page = $this->page(self::MODERATED);

    $item = $this->deliver($page);

    $this->assertTrue($item->isNeedsReview());
    $this->assertSame(['draft'], $item->getData(['#moderation_state']));
    $this->assertTrue($item->acceptTranslation());
    $this->assertFalse($this->reloadPage($page)->hasTranslation('de'));
    $german = $this->latest($page, 'de');
    $this->assertSame('[de] Opening hours', $german->label());
    $this->assertSame('draft', $german->get('moderation_state')->value);
  }

  public function testKeepsThePublishedStateOfAnExistingModeratedTranslation(): void {
    $page = $this->page(self::MODERATED);
    $page->addTranslation('de', ['title' => 'Öffnungszeiten', 'moderation_state' => 'published'])->save();

    $item = $this->deliver($page);

    $this->assertSame(['published'], $item->getData(['#moderation_state']));
    $this->assertTrue($item->acceptTranslation());
    $german = $this->reloadPage($page)->getTranslation('de');
    $this->assertSame('[de] Opening hours', $german->label());
    $this->assertSame('published', $german->get('moderation_state')->value);
  }

  public function testDraftModeSavesModeratedContentAsDraftAtOnce(): void {
    $page = $this->page(self::MODERATED);

    $item = $this->deliver($page, ['import_mode' => 'draft']);

    $this->assertTrue($item->isAccepted());
    $this->assertTrue($this->reload($item->getJob())->isFinished());
    $this->assertFalse($this->reloadPage($page)->hasTranslation('de'));
    $german = $this->latest($page, 'de');
    $this->assertSame('[de] Opening hours', $german->label());
    $this->assertSame('draft', $german->get('moderation_state')->value);
    $this->assertSame((int) $this->editor->id(), (int) $german->getRevisionUserId());
    $this->assertSame(0, (int) $this->container->get('current_user')->id());
    $this->assertStringEndsWith('/languages/de/imported?delivery_id=d-1', $this->requestsAfter(count($this->history) - 1)[0]);
  }

  public function testDraftModeTurnsUpdatesOfPublishedTranslationsIntoDrafts(): void {
    $page = $this->page(self::MODERATED);
    $page->addTranslation('de', ['title' => 'Öffnungszeiten', 'moderation_state' => 'published'])->save();

    $this->deliver($page, ['import_mode' => 'draft']);

    $this->assertSame('Öffnungszeiten', $this->reloadPage($page)->getTranslation('de')->label());
    $german = $this->latest($page, 'de');
    $this->assertSame('[de] Opening hours', $german->label());
    $this->assertSame('draft', $german->get('moderation_state')->value);
  }

  public function testDraftModeLeavesContentWithoutWorkflowInReview(): void {
    $page = $this->page(self::PUBLISHABLE);

    $item = $this->deliver($page, ['import_mode' => 'draft']);

    $this->assertTrue($item->isNeedsReview());
    $this->assertSame([FALSE], $item->getData(['#published']));
    $this->assertFalse($this->reloadPage($page)->hasTranslation('de'));
  }

  public function testDraftModeImportsCorrectionsAsNewDrafts(): void {
    $page = $this->page(self::MODERATED);
    [$german, $reference, $xliff] = $this->send([$page], ['import_mode' => 'draft']);
    $this->queueReady($reference, 'de', 'd-1', self::translated($xliff, 'de', '[de] '));
    $this->puller()->pull($reference);

    $this->queueReady($reference, 'de', 'd-2', self::translated($xliff, 'de', '[de, corrected] '));
    $this->puller()->pull($reference);

    $this->assertTrue($this->item($german)->isAccepted());
    $latest = $this->latest($page, 'de');
    $this->assertSame('[de, corrected] Opening hours', $latest->label());
    $this->assertSame('draft', $latest->get('moderation_state')->value);
  }

  public function testDraftModeKeepsTheItemInReviewWhenTheAcceptFails(): void {
    $page = $this->page(self::MODERATED);

    $item = $this->deliver($page, ['import_mode' => 'draft'], str_repeat('Lang ', 50));

    $this->assertTrue($item->isNeedsReview());
    $this->assertFalse($this->reloadPage($page)->hasTranslation('de'));
    $this->assertNull($this->latestOrNull($page, 'de'));
    $messages = implode("\n", array_map(static fn ($message): string => (string) $message->getMessage(), $item->getMessages()));
    $this->assertStringContainsString('cannot be accepted', $messages);
    $this->assertStringEndsWith('/languages/de/imported?delivery_id=d-1', $this->requestsAfter(count($this->history) - 1)[0]);
  }

  public function testDoesNotHideWhenThePublishedFieldIsSharedByAllLanguages(): void {
    $status = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('node')['status'];
    $status->getConfig(self::PUBLISHABLE)->setTranslatable(FALSE)->save();
    $page = $this->page(self::PUBLISHABLE);

    $item = $this->deliver($page);

    $this->assertNull($item->getData(['#published']));
    $this->assertTrue($item->acceptTranslation());
    $this->assertTrue($this->reloadPage($page)->isPublished());
  }

  public function testHidesNewTranslationsAfterTheEditorDeletedTheOldOne(): void {
    $page = $this->page(self::PUBLISHABLE);
    $page->addTranslation('de', ['title' => 'Öffnungszeiten'])->setNewRevision();
    $page->save();
    $page->removeTranslation('de');
    $page->setNewRevision();
    $page->save();

    $item = $this->deliver($page);

    $this->assertSame([FALSE], $item->getData(['#published']));
  }

  public function testLeavesUpdatesToTheSiteDefaultModerationState(): void {
    $this->config('tmgmt_content.settings')->set('default_moderation_states', ['editorial' => 'draft'])->save();
    $page = $this->page(self::MODERATED);
    $page->addTranslation('de', ['title' => 'Öffnungszeiten', 'moderation_state' => 'published'])->save();

    $item = $this->deliver($page);

    $this->assertNull($item->getData(['#moderation_state']));
    $this->assertTrue($item->acceptTranslation());
    $this->assertSame('Öffnungszeiten', $this->reloadPage($page)->getTranslation('de')->label());
    $this->assertSame('draft', $this->latest($page, 'de')->get('moderation_state')->value);
  }

  public function testDraftModeKeepsTheItemInReviewWhenTheSaveFails(): void {
    $page = $this->page(self::MODERATED);
    [$german, $reference, $xliff] = $this->send([$page], ['import_mode' => 'draft']);
    $this->queueReady($reference, 'de', 'd-1', self::translated($xliff, 'de', '[de] '));
    $this->container->get('state')->set('tmgmt_digitaltolk_test.refuse_save', TRUE);

    $this->puller()->pull($reference);

    $item = $this->item($german);
    $this->assertTrue($item->isNeedsReview());
    $messages = implode("\n", array_map(static fn ($message): string => (string) $message->getMessage(), $item->getMessages()));
    $this->assertStringContainsString('The site refused the save.', $messages);
    $this->assertStringEndsWith('/languages/de/imported?delivery_id=d-1', $this->requestsAfter(count($this->history) - 1)[0]);
    $this->assertSame(0, (int) $this->container->get('current_user')->id());
  }

  public function testHidesNewModeratedTranslationsWhenTheWorkflowHasNoPendingDraftState(): void {
    $this->makeEveryStateDefaultRevision();
    $page = $this->page(self::MODERATED);

    $item = $this->deliver($page, ['import_mode' => 'draft']);

    $this->assertTrue($item->isNeedsReview());
    $this->assertSame(['draft'], $item->getData(['#moderation_state']));
    $this->assertTrue($item->acceptTranslation());
    $german = $this->reloadPage($page)->getTranslation('de');
    $this->assertSame('draft', $german->get('moderation_state')->value);
    $this->assertFalse($german->isPublished());
    $this->assertTrue($this->reloadPage($page)->getTranslation('en')->isPublished());
  }

  public function testTheFormRefusesDraftModeWhenTheWorkflowHasNoPendingDraftState(): void {
    $this->makeEveryStateDefaultRevision();

    $state = $this->submitSettings(['import_mode' => 'draft']);

    $this->assertArrayHasKey('settings][import_mode', $state->getErrors());
  }

  public function testTheFormSavesDraftModeWhenWorkflowsExist(): void {
    $state = $this->submitSettings(['import_mode' => 'draft', 'hide_new_translations' => NULL]);

    $this->assertSame([], $state->getErrors());
    $stored = $this->storedTranslator();
    $this->assertSame('draft', $stored->getSetting('import_mode'));
    $this->assertFalse($stored->getSetting('hide_new_translations'));
  }

  public function testTheFormRefusesDraftModeWithoutWorkflows(): void {
    $this->container->get('entity_type.manager')->getStorage('workflow')->load('editorial')->delete();

    $state = $this->submitSettings(['import_mode' => 'draft']);

    $this->assertArrayHasKey('settings][import_mode', $state->getErrors());
    $this->assertSame('review', $this->storedTranslator()->getSetting('import_mode'));
  }

  private function makeEveryStateDefaultRevision(): void {
    $workflow = $this->container->get('entity_type.manager')->getStorage('workflow')->load('editorial');
    $moderation = $workflow->getTypePlugin();
    $configuration = $moderation->getConfiguration();
    foreach (array_keys($configuration['states']) as $state) {
      $configuration['states'][$state]['default_revision'] = TRUE;
    }
    $moderation->setConfiguration($configuration);
    $workflow->save();
  }

  private function page(string $type): NodeInterface {
    $values = ['type' => $type, 'title' => 'Opening hours', 'langcode' => 'en', 'uid' => $this->author->id()];
    $values += $type === self::MODERATED ? ['moderation_state' => 'published'] : ['status' => 1];
    $page = Node::create($values);
    $page->save();
    return $page;
  }

  private function deliver(NodeInterface $page, array $settings = [], string $prefix = '[de] '): JobItemInterface {
    [$german, $reference, $xliff] = $this->send([$page], $settings);
    $this->queueReady($reference, 'de', 'd-1', self::translated($xliff, 'de', $prefix));
    $this->puller()->pull($reference);
    return $this->item($german);
  }

  private function send(array $pages, array $settings): array {
    foreach ($settings as $name => $value) {
      $this->translator->setSetting($name, $value);
    }
    $this->translator->save();
    $jobs = [];
    foreach (['de', 'fr'] as $language) {
      $job = $this->createJob('en', $language, (int) $this->editor->id(), ['translator' => 'digitaltolk']);
      foreach ($pages as $page) {
        $job->addItem('content', $page->getEntityTypeId(), $page->id());
      }
      $jobs[] = $job;
    }
    [$reference, $xliff] = $this->sendJobs($jobs);
    return [$this->reload($jobs[0]), $reference, $xliff];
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

  private function reloadPage(NodeInterface $page): NodeInterface {
    $storage = $this->nodes();
    $storage->resetCache([$page->id()]);
    $page = $storage->load($page->id());
    assert($page instanceof NodeInterface);
    return $page;
  }

  private function latestOrNull(NodeInterface $page, string $language): ?NodeInterface {
    $storage = $this->nodes();
    $storage->resetCache([$page->id()]);
    $revisionId = $storage->getLatestTranslationAffectedRevisionId($page->id(), $language);
    $revision = $revisionId !== NULL ? $storage->loadRevision($revisionId) : NULL;
    if (!$revision instanceof NodeInterface) {
      return NULL;
    }
    return $revision->hasTranslation($language) ? $revision->getTranslation($language) : NULL;
  }

  private function nodes(): TranslatableRevisionableStorageInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    assert($storage instanceof TranslatableRevisionableStorageInterface);
    return $storage;
  }

  private function latest(NodeInterface $page, string $language): NodeInterface {
    $revision = $this->latestOrNull($page, $language);
    $this->assertNotNull($revision);
    return $revision;
  }

  private function submitSettings(array $values): FormStateInterface {
    $form_object = $this->container->get('entity_type.manager')->getFormObject('tmgmt_translator', 'edit');
    $form_object->setEntity($this->storedTranslator());
    $state = (new FormState())->setValues([
      'label' => 'DigitalTolk',
      'plugin' => 'digitaltolk',
      'settings' => $values + [
        'adapter_url' => 'https://gw.example/api/',
        'tenant' => '',
        'storage_hosts' => '',
        'token' => '',
        'connection_key' => '',
      ],
      'op' => 'Save',
    ]);
    $this->responses->append(self::success(200, self::ping()), self::success(200, self::ping()));
    $this->container->get('form_builder')->submitForm($form_object, $state);
    return $state;
  }

  private function storedTranslator(): TranslatorInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('tmgmt_translator');
    $storage->resetCache(['digitaltolk']);
    $translator = $storage->load('digitaltolk');
    assert($translator instanceof TranslatorInterface);
    return $translator;
  }

}
