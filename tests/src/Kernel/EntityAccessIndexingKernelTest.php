<?php

declare(strict_types=1);

namespace Drupal\Tests\scolta\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Tag1\Scolta\Index\CachedContentReference;
use Tag1\Scolta\Index\TimestampManifest;
use Tag1\Scolta\Storage\FilesystemDriver;

/**
 * Public index items follow anonymous access at build time.
 *
 * @group scolta
 */
class EntityAccessIndexingKernelTest extends KernelTestBase {

  use ContentTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'scolta', 'node', 'field', 'filter', 'text', 'language',
    'taxonomy', 'node_access_test', 'scolta_access_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['node', 'user', 'taxonomy_term'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'scolta', 'field', 'node', 'filter']);
    user_role_grant_permissions('anonymous', ['access content']);
    $this->createContentType(['type' => 'article']);
    $this->createContentType(['type' => 'page']);
    $this->config('scolta.settings')->set('entity_types.node', ['article'])->save();
    \Drupal::state()->set('node_access_test.private', TRUE);
    $this->field('private', 'integer');
    $this->container->get('database')->delete('node_access')->condition('nid', 0)->execute();
  }

  /**
   * Add a field to articles.
   */
  private function field(string $name, string $type, array $settings = [], int $cardinality = 1): void {
    FieldStorageConfig::create([
      'field_name' => $name,
      'entity_type' => 'node',
      'type' => $type,
      'settings' => $settings,
      'cardinality' => $cardinality,
    ])->save();
    FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'article', 'label' => $name])->save();
  }

  /**
   * Create a published node owned by an authenticated user.
   */
  private function node(array $values = []): Node {
    $node = Node::create($values + ['type' => 'article', 'uid' => 1, 'title' => 'Public article', 'status' => 1]);
    $node->save();
    return $node;
  }

  /**
   * SQL grants and bundle selection apply for either builder account.
   */
  public function testGrants(): void {
    $adminUser = $this->createUser([], NULL, TRUE, ['uid' => 1]);
    $public = $this->node();
    $private = $this->node(['private' => 1]);
    $otherBundle = $this->node(['type' => 'page']);
    $last = $this->node();
    $gatherer = $this->container->get('scolta.content_gatherer');
    foreach ([FALSE, TRUE] as $admin) {
      if ($admin) {
        $this->container->get('current_user')->setAccount($adminUser);
      }
      $ids = [$public->id(), $private->id(), $otherBundle->id(), ...range(1000, 1200), $last->id()];
      $this->assertSame(2, $gatherer->gatherCount('node', ''));
      $this->assertEquals([$public->id(), $last->id()], $gatherer->publishedIds('node', $ids));
      $this->assertEquals([$public->id(), $last->id()], $gatherer->publishedIdsInBundle('node'));
      $items = iterator_to_array($gatherer->gather('node', '', 'Test'), FALSE);
      $expected = ['node:' . $public->id(), 'node:' . $last->id()];
      $this->assertSame($expected, array_column($items, 'id'));
      $explicit = iterator_to_array($gatherer->gatherByIds('node', $ids, 'Test'));
      $this->assertSame($expected, array_column($explicit, 'id'));
    }
  }

  /**
   * Both manifest readers revalidate translations, rendered text and mappings.
   *
   * @dataProvider gatherPaths
   */
  public function testManifestAccess(bool $byIds): void {
    foreach (['ca', 'fr'] as $langcode) {
      ConfigurableLanguage::createFromLangcode($langcode)->save();
    }
    Vocabulary::create(['vid' => 'topics', 'name' => 'Topics'])->save();
    $terms = [];
    foreach (['Public term', 'Restricted term'] as $label) {
      $term = Term::create(['vid' => 'topics', 'name' => $label]);
      $term->addTranslation('ca', ['name' => $label . ' ca']);
      $term->save();
      $terms[] = $term->id();
    }
    $this->field('field_topics', 'entity_reference', ['target_type' => 'taxonomy_term'], -1);
    $this->field('field_note', 'string');
    FilterFormat::create([
      'format' => 'limited',
      'name' => 'Limited',
      'filters' => ['filter_html' => ['status' => TRUE, 'settings' => ['allowed_html' => '<p>']]],
    ])->save();
    $this->container->get('entity_display.repository')->getViewDisplay('node', 'article')
      ->setComponent('field_note', ['type' => 'string'])->save();
    $this->config('scolta.settings')->set('view_mode', 'default')->set('field_mappings', [
      'filters' => ['field_topics' => 'topics', 'field_note' => 'note', 'body' => 'description'],
      'sortable' => ['field_note' => 'note'],
    ])->save();
    $node = $this->node([
      'field_topics' => $terms,
      'field_note' => 'Internal note',
      'body' => ['value' => '<p title="Internal attribute">Public description</p>', 'format' => 'limited'],
    ]);
    $node->addTranslation('ca', ['title' => 'Catalan translation', 'status' => 1, 'field_topics' => $terms]);
    $node->addTranslation('fr', ['title' => 'Unpublished translation', 'status' => 0]);
    $node->save();
    $gatherer = $this->container->get('scolta.content_gatherer');
    $manifest = new TimestampManifest(sys_get_temp_dir() . '/scolta-access-' . uniqid(), new FilesystemDriver());
    $read = fn() => iterator_to_array($byIds
      ? $gatherer->gatherByIds('node', [$node->id()], 'Test', $manifest)
      : $gatherer->gather('node', '', 'Test', NULL, $manifest), FALSE);
    $before = $read();
    $this->assertEqualsCanonicalizing(['en', 'ca'], array_column($before, 'language'));
    $catalan = array_column($before, NULL, 'language')['ca'];
    $this->assertSame('Public term ca, Restricted term ca', $catalan->filters['topics']);
    $english = array_column($before, NULL, 'language')['en'];
    $this->assertSame('Public term, Restricted term', $english->filters['topics']);
    $this->assertSame('Public description', $english->filters['description']);
    $this->assertSame('Internal note', $english->sortable['note']);
    $this->assertStringContainsString('Internal note', $english->bodyHtml);

    // A mapped reference can change access without changing the body hash.
    \Drupal::state()->set('scolta_access_test.hide_term', TRUE);
    $this->container->get('entity_type.manager')->getAccessControlHandler('taxonomy_term')->resetCache();
    $byLanguage = array_column($read(), NULL, 'language');
    $this->assertSame('Public term ca', $byLanguage['ca']->filters['topics']);
    $warm = $byLanguage['en'];
    $this->assertInstanceOf(CachedContentReference::class, $warm);
    $this->assertSame('Public term', $warm->filters['topics']);

    \Drupal::state()->set('node_access_test_secret_catalan', TRUE);
    \Drupal::state()->set('scolta_access_test.hide_note', TRUE);
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $after = $read();
    $this->assertSame(['en'], array_column($after, 'language'));
    $this->assertSame('Public term', $after[0]->filters['topics']);
    $this->assertArrayNotHasKey('note', $after[0]->filters);
    $this->assertArrayNotHasKey('note', $after[0]->sortable);
    $this->assertStringNotContainsString('Internal note', $after[0]->bodyHtml);
  }

  /**
   * Both ways to read the manifest.
   */
  public static function gatherPaths(): array {
    return [[FALSE], [TRUE]];
  }

}
