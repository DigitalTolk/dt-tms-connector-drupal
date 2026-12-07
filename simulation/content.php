<?php

declare(strict_types=1);

use Drupal\block_content\Entity\BlockContent;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\layout_builder\Entity\LayoutBuilderEntityViewDisplay;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\media\Entity\Media;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\taxonomy\Entity\Term;
use Drupal\tmgmt\Entity\Translator;
use Drupal\workflows\Entity\Workflow;

function sim_field(string $entityType, string $bundle, string $name, string $type, string $label, array $storage = [], array $settings = [], bool $translatable = TRUE, int $cardinality = 1): void {
  if (!FieldStorageConfig::loadByName($entityType, $name)) {
    FieldStorageConfig::create([
      'entity_type' => $entityType,
      'field_name' => $name,
      'type' => $type,
      'settings' => $storage,
      'cardinality' => $cardinality,
    ])->save();
  }
  FieldConfig::create([
    'entity_type' => $entityType,
    'bundle' => $bundle,
    'field_name' => $name,
    'label' => $label,
    'settings' => $settings,
    'translatable' => $translatable,
  ])->save();
  EntityFormDisplay::load("$entityType.$bundle.default")?->setComponent($name)->save();
}

function sim_html(string $text): array {
  return ['value' => "<p>$text</p>", 'format' => 'basic_html'];
}

function sim_translatable(string $entityType, string $bundle): void {
  \Drupal::service('content_translation.manager')->setEnabled($entityType, $bundle, TRUE);
  \Drupal::entityTypeManager()->clearCachedDefinitions();
  \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
}

function sim_image(string $name): File {
  $uri = "public://$name.png";
  $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
  \Drupal::service('file_system')->saveData($png, $uri);
  $file = File::create(['uri' => $uri, 'status' => 1]);
  $file->save();
  return $file;
}

foreach (['de', 'fr'] as $langcode) {
  if (!ConfigurableLanguage::load($langcode)) {
    ConfigurableLanguage::createFromLangcode($langcode)->save();
  }
}

sim_field('node', 'article', 'field_link', 'link', 'Read more', [], ['title' => 2]);
sim_field('node', 'article', 'field_metatag', 'metatag', 'Meta tags');
sim_field('node', 'article', 'field_media', 'entity_reference', 'Media', ['target_type' => 'media'], [
  'handler' => 'default:media',
  'handler_settings' => ['target_bundles' => ['image' => 'image']],
]);
\Drupal::configFactory()->getEditable('tmgmt_content.settings')
  ->set('embedded_fields', ['node' => ['field_media' => TRUE]])
  ->save();

foreach (['text' => 'Text', 'teaser' => 'Teaser', 'group' => 'Group'] as $id => $label) {
  ParagraphsType::create(['id' => $id, 'label' => $label])->save();
  EntityFormDisplay::create(['targetEntityType' => 'paragraph', 'bundle' => $id, 'mode' => 'default', 'status' => TRUE])->save();
}
sim_field('paragraph', 'text', 'field_text', 'text_long', 'Text');
sim_field('paragraph', 'teaser', 'field_teaser_image', 'image', 'Image');
sim_field('paragraph', 'teaser', 'field_teaser_link', 'link', 'Link', [], ['title' => 2]);
sim_field('paragraph', 'group', 'field_group_title', 'string', 'Group title');
sim_field('paragraph', 'group', 'field_children', 'entity_reference_revisions', 'Children', ['target_type' => 'paragraph'], [
  'handler' => 'default:paragraph',
  'handler_settings' => ['target_bundles' => NULL],
], FALSE, -1);

NodeType::create(['type' => 'landing', 'name' => 'Landing page'])->save();
EntityFormDisplay::create(['targetEntityType' => 'node', 'bundle' => 'landing', 'mode' => 'default', 'status' => TRUE])
  ->setComponent('title')
  ->save();
sim_field('node', 'landing', 'field_sections', 'entity_reference_revisions', 'Sections', ['target_type' => 'paragraph'], [
  'handler' => 'default:paragraph',
  'handler_settings' => ['target_bundles' => NULL],
], FALSE, -1);

$workflow = Workflow::load('editorial');
$workflow->getTypePlugin()->addEntityTypeAndBundle('node', 'landing');
$workflow->save();

$display = LayoutBuilderEntityViewDisplay::load('node.page.default');
$display->enableLayoutBuilder()->setOverridable()->save();

foreach ([
  ['node', 'article'],
  ['node', 'page'],
  ['node', 'landing'],
  ['paragraph', 'text'],
  ['paragraph', 'teaser'],
  ['paragraph', 'group'],
  ['media', 'image'],
  ['taxonomy_term', 'tags'],
  ['menu_link_content', 'menu_link_content'],
  ['block_content', 'basic'],
] as [$entityType, $bundle]) {
  sim_translatable($entityType, $bundle);
}

\Drupal::configFactory()->getEditable('system.site')->set('slogan', 'Interpreters on demand')->save();
\Drupal::configFactory()->getEditable('views.view.frontpage')->set('display.default.display_options.title', 'Latest news')->save();

$term = Term::create([
  'vid' => 'tags',
  'name' => 'Interpreting',
  'description' => sim_html('Spoken language services.'),
]);
$term->save();

$media = Media::create([
  'bundle' => 'image',
  'name' => 'Office photo',
  'field_media_image' => ['target_id' => sim_image('office')->id(), 'alt' => 'Our office in Stockholm'],
]);
$media->save();
$embedded = Media::create([
  'bundle' => 'image',
  'name' => 'Team photo',
  'field_media_image' => ['target_id' => sim_image('team')->id(), 'alt' => 'The translation team'],
]);
$embedded->save();

$article = Node::create([
  'type' => 'article',
  'title' => 'About interpreting',
  'body' => [
    'value' => '<p>We book <strong>interpreters</strong> for hospitals.</p><drupal-media data-entity-type="media" data-entity-uuid="' . $embedded->uuid() . '"></drupal-media>',
    'summary' => 'Interpreters for hospitals.',
    'format' => 'full_html',
  ],
  'field_link' => ['uri' => 'https://example.com/booking', 'title' => 'Book an interpreter'],
  'field_metatag' => json_encode(['description' => 'How we book interpreters.']),
  'field_tags' => [$term->id()],
  'field_media' => [$media->id()],
  'field_image' => ['target_id' => sim_image('article')->id(), 'alt' => 'An interpreter at work'],
  'path' => ['alias' => '/about-interpreting'],
  'status' => 1,
]);
$article->save();

$long = Node::create([
  'type' => 'article',
  'title' => str_repeat('Long title ', 23),
  'status' => 1,
]);
$long->save();

function sim_sections(): array {
  $nested = Paragraph::create(['type' => 'text', 'field_text' => sim_html('Nested text inside a group.')]);
  $group = Paragraph::create([
    'type' => 'group',
    'field_group_title' => 'Our services',
    'field_children' => [$nested],
  ]);
  $text = Paragraph::create(['type' => 'text', 'field_text' => sim_html('Welcome to the landing page.')]);
  $teaser = Paragraph::create([
    'type' => 'teaser',
    'field_teaser_image' => [
      'target_id' => sim_image('teaser-' . bin2hex(random_bytes(3)))->id(),
      'alt' => 'A teaser image',
    ],
    'field_teaser_link' => ['uri' => 'https://example.com/contact', 'title' => 'Contact us'],
  ]);
  return [$text, $teaser, $group];
}

$published = Node::create([
  'type' => 'landing',
  'title' => 'Published landing',
  'field_sections' => sim_sections(),
  'moderation_state' => 'published',
]);
$published->save();

$drafted = Node::create([
  'type' => 'landing',
  'title' => 'Landing with a draft',
  'field_sections' => sim_sections(),
  'moderation_state' => 'published',
]);
$drafted->save();
$drafted->setTitle('Landing with a draft, new wording');
$drafted->set('moderation_state', 'draft');
$drafted->setNewRevision();
$drafted->save();

$block = BlockContent::create(['type' => 'basic', 'info' => 'Contact box', 'body' => sim_html('Call us any day.')]);
$block->save();

$inline = BlockContent::create([
  'type' => 'basic',
  'info' => 'Inline block',
  'reusable' => FALSE,
  'body' => sim_html('Text inside the layout.'),
]);
$page = Node::create(['type' => 'page', 'title' => 'Layout page', 'body' => sim_html('Page body.'), 'status' => 1]);
$section = new Section('layout_onecol');
$section->appendComponent(new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
  'id' => 'inline_block:basic',
  'label' => 'Inline block',
  'label_display' => 'visible',
  'provider' => 'layout_builder',
  'block_serialized' => serialize($inline),
]));
$page->set('layout_builder__layout', [$section]);
$page->save();

$link = MenuLinkContent::create([
  'title' => 'About us',
  'link' => ['uri' => 'entity:node/' . $article->id()],
  'menu_name' => 'main',
]);
$link->save();

$translator = Translator::load('digitaltolk')
  ?? Translator::create(['name' => 'digitaltolk', 'label' => 'DigitalTolk', 'plugin' => 'digitaltolk']);
$translator->setSetting('adapter_url', getenv('ADAPTER_URL') ?: 'http://host.docker.internal:9878/');
$translator->setAutoAccept(FALSE);
$translator->save();

\Drupal::state()->set('tmgmt_simulation.items', [
  'content' => [
    'node' => [
      'article' => (int) $article->id(),
      'long' => (int) $long->id(),
      'published' => (int) $published->id(),
      'drafted' => (int) $drafted->id(),
      'page' => (int) $page->id(),
    ],
    'taxonomy_term' => ['term' => (int) $term->id()],
    'menu_link_content' => ['menu' => (int) $link->id()],
    'block_content' => ['block' => (int) $block->id()],
  ],
  'media' => ['field' => (int) $media->id(), 'embedded' => (int) $embedded->id()],
]);

print "Simulation content created.\n";
