<?php

declare(strict_types=1);

namespace Drupal\Tests\scolta\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\scolta\Batch\ScoltaBatchOperations;
use Drupal\scolta\Form\ScoltaSettingsForm;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Psr\Log\AbstractLogger;
use Tag1\Scolta\Export\ContentItem;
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
   * The settings form queues only public candidates and counts those IDs.
   */
  public function testSettingsRebuildBatch(): void {
    $admin = $this->createUser([], NULL, TRUE, ['uid' => 1]);
    $public = $this->node();
    $this->node(['private' => 1]);
    $this->node(['status' => 0]);
    $this->node(['type' => 'page']);
    $this->container->get('current_user')->setAccount($admin);

    $form = [];
    ScoltaSettingsForm::create($this->container)->rebuildSubmit($form, new FormState());
    $ids = [];
    foreach (batch_get()['sets'] as $set) {
      foreach ($set['operations'] as [$callback, $args]) {
        if ($callback === [ScoltaBatchOperations::class, 'loadAndProcessChunk']) {
          [, $entityType, $chunk, $totalCount] = $args;
          $this->assertSame('node', $entityType);
          $this->assertSame(1, $totalCount);
          array_push($ids, ...$chunk);
        }
      }
    }
    $this->assertEquals([$public->id()], $ids);
  }

  /**
   * The indexed date follows anonymous field access.
   */
  public function testChangedFieldAccess(): void {
    $node = $this->node(['changed' => 1609502400]);
    $gatherer = $this->container->get('scolta.content_gatherer');
    $read = fn() => iterator_to_array($gatherer->gatherByIds('node', [$node->id()], 'Test'), FALSE);
    $this->assertSame(['2021-01-01'], array_column($read(), 'date'));

    \Drupal::state()->set('scolta_access_test.hide_changed', TRUE);
    $this->assertSame([''], array_column($read(), 'date'));
  }

  /**
   * Entities without a changed field are indexed with an empty date.
   */
  public function testMissingChangedField(): void {
    $this->enableModules(['entity_test']);
    $this->installEntitySchema('entity_test');
    user_role_grant_permissions('anonymous', ['view test entity']);
    $entity = EntityTest::create(['name' => 'Undated item']);
    $entity->save();

    $items = $this->container->get('scolta.content_gatherer')->gatherByIds('entity_test', [$entity->id()], 'Test');
    $this->assertSame([''], array_column(iterator_to_array($items, FALSE), 'date'));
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
    $read = fn(bool $force = FALSE) => iterator_to_array($byIds
      ? $gatherer->gatherByIds('node', [$node->id()], 'Test', $manifest, $force)
      : $gatherer->gather('node', '', 'Test', NULL, $manifest, $force), FALSE);
    $before = $read();
    $this->assertEqualsCanonicalizing(['en', 'ca'], array_column($before, 'language'));
    $catalan = array_column($before, NULL, 'language')['ca'];
    $this->assertSame(['Public term ca', 'Restricted term ca'], $catalan->filters['topics']);
    $english = array_column($before, NULL, 'language')['en'];
    $this->assertSame(['Public term', 'Restricted term'], $english->filters['topics']);
    $this->assertSame('Public description', $english->filters['description']);
    $this->assertSame('Internal note', $english->sortable['note']);
    $this->assertStringContainsString('Internal note', $english->bodyHtml);

    // Unchanged, the entity is served from the manifest without a load.
    $this->assertContainsOnlyInstancesOf(CachedContentReference::class, $read());

    // An access hook can hide a mapped reference with no save, no grant row
    // and no permission change, which only a forced build sees.
    \Drupal::state()->set('scolta_access_test.hide_term', TRUE);
    $this->container->get('entity_type.manager')->getAccessControlHandler('taxonomy_term')->resetCache();
    $byLanguage = array_column($read(TRUE), NULL, 'language');
    $this->assertSame('Public term ca', $byLanguage['ca']->filters['topics']);
    $this->assertSame('Public term', $byLanguage['en']->filters['topics']);
    // The forced build rewrote the records the next plain one reuses.
    $warm = array_column($read(), NULL, 'language');
    $this->assertContainsOnlyInstancesOf(CachedContentReference::class, $warm);
    $this->assertSame('Public term ca', $warm['ca']->filters['topics']);
    $this->assertSame('Public term', $warm['en']->filters['topics']);

    \Drupal::state()->set('node_access_test_secret_catalan', TRUE);
    \Drupal::state()->set('scolta_access_test.hide_note', TRUE);
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $after = $read(TRUE);
    $this->assertSame(['en'], array_column($after, 'language'));
    $this->assertSame('Public term', $after[0]->filters['topics']);
    $this->assertArrayNotHasKey('note', $after[0]->filters);
    $this->assertArrayNotHasKey('note', $after[0]->sortable);
    $this->assertStringNotContainsString('Internal note', $after[0]->bodyHtml);
    $warm = $read();
    $this->assertSame(['en'], array_column($warm, 'language'));
    $this->assertContainsOnlyInstancesOf(CachedContentReference::class, $warm);
    $this->assertArrayNotHasKey('note', $warm[0]->filters);
  }

  /**
   * An anonymous permission change makes a plain build re-render.
   *
   * Nothing is saved and no grant row changes, so only the access fingerprint
   * the manifest records can tell the build its entries are stale.
   */
  public function testPermissionChangeForcesRebuild(): void {
    $this->field('field_secret', 'string');
    $this->container->get('entity_display.repository')->getViewDisplay('node', 'article')
      ->setComponent('field_secret', ['type' => 'string'])->save();
    $this->config('scolta.settings')->set('view_mode', 'default')->save();
    $this->node([
      'field_secret' => 'Open sesame',
      'body' => ['value' => 'Public body', 'format' => 'plain_text'],
    ]);
    $logged = [];
    $this->container->get('logger.factory')->addLogger(new class($logged) extends AbstractLogger {

      public function __construct(private array &$messages) {}

      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->messages[] = (string) $message;
      }

    });
    $manifest = new TimestampManifest(sys_get_temp_dir() . '/scolta-fingerprint-' . uniqid(), new FilesystemDriver());
    $read = function () use ($manifest): array {
      $gatherer = $this->container->get('scolta.content_gatherer');
      return iterator_to_array($gatherer->gather('node', '', 'Test', NULL, $manifest), FALSE);
    };
    $rendered = function (array $items): string {
      $this->assertCount(1, $items);
      $this->assertInstanceOf(ContentItem::class, $items[0], 'The entity is rendered again, not served from the manifest.');
      return $items[0]->bodyHtml;
    };

    $this->assertStringNotContainsString('Open sesame', $rendered($read()));
    $this->assertContainsOnlyInstancesOf(CachedContentReference::class, $read());
    $this->assertSame([], $logged);

    user_role_grant_permissions('anonymous', ['view scolta access test secret']);
    $this->assertStringContainsString('Open sesame', $rendered($read()));
    $this->assertCount(1, preg_grep('/anonymous role.s permissions changed/', $logged));
    $this->assertContainsOnlyInstancesOf(CachedContentReference::class, $read());

    user_role_revoke_permissions('anonymous', ['view scolta access test secret']);
    $this->assertStringNotContainsString('Open sesame', $rendered($read()));
    $this->assertCount(2, preg_grep('/anonymous role.s permissions changed/', $logged), 'A new change is reported again.');
    $this->assertContainsOnlyInstancesOf(CachedContentReference::class, $read());

    // A module install is not in the fingerprint: most do not touch access,
    // and re-rendering the corpus after each one would cost a cold build.
    $this->enableModules(['help']);
    $this->assertContainsOnlyInstancesOf(CachedContentReference::class, $read());
  }

  /**
   * A grant row change with no save applies on a plain build.
   */
  public function testGrantRowChangeOnPlainBuild(): void {
    $node = $this->node(['body' => ['value' => 'Granted body', 'format' => 'plain_text']]);
    $gatherer = $this->container->get('scolta.content_gatherer');
    $manifest = new TimestampManifest(sys_get_temp_dir() . '/scolta-grants-' . uniqid(), new FilesystemDriver());
    $read = fn() => iterator_to_array($gatherer->gather('node', '', 'Test', NULL, $manifest), FALSE);
    $this->assertCount(1, $read());
    $this->assertContainsOnlyInstancesOf(CachedContentReference::class, $read());

    // An access module rebuilding its grants takes the node's public grant
    // away without saving the node.
    $this->container->get('database')->delete('node_access')->condition('nid', $node->id())->execute();
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $this->assertSame([], $read());
  }

  /**
   * A plain build sees a change saved to one translation alone.
   *
   * A save moves `changed` only on the translations it touched, so the
   * manifest's timestamp must be the latest of them.
   */
  public function testTranslationOnlyChange(): void {
    ConfigurableLanguage::createFromLangcode('ca')->save();
    $node = $this->node(['body' => ['value' => 'English body', 'format' => 'plain_text'], 'changed' => 1000]);
    $node->addTranslation('ca', [
      'title' => 'Catalan',
      'status' => 1,
      'changed' => 1000,
      'body' => ['value' => 'Catalan body', 'format' => 'plain_text'],
    ]);
    $node->save();
    $gatherer = $this->container->get('scolta.content_gatherer');
    $manifest = new TimestampManifest(sys_get_temp_dir() . '/scolta-translation-' . uniqid(), new FilesystemDriver());
    $read = fn() => iterator_to_array($gatherer->gather('node', '', 'Test', NULL, $manifest), FALSE);
    $this->assertEqualsCanonicalizing(['en', 'ca'], array_column($read(), 'language'));

    // Unpublish the Catalan translation in a later request; the English row
    // keeps its changed time.
    $node = Node::load($node->id());
    $node->getTranslation('ca')->setUnpublished()->setChangedTime(2000);
    $node->save();
    $rows = $this->container->get('database')->select('node_field_data', 'n')
      ->fields('n', ['langcode', 'changed'])->condition('nid', $node->id())->execute()->fetchAllKeyed();
    $this->assertEquals(['en' => 1000, 'ca' => 2000], $rows);

    $this->assertSame(['en'], array_column($read(), 'language'));
  }

  /**
   * A plain build drops a translation whose own grant rows hide it.
   *
   * Nothing is saved, and the node's original language keeps its grant.
   */
  public function testTranslationGrantRevoked(): void {
    ConfigurableLanguage::createFromLangcode('ca')->save();
    $node = $this->node(['body' => ['value' => 'English body', 'format' => 'plain_text']]);
    $node->addTranslation('ca', [
      'title' => 'Catalan',
      'status' => 1,
      'body' => ['value' => 'Catalan body', 'format' => 'plain_text'],
    ]);
    $node->save();
    $gatherer = $this->container->get('scolta.content_gatherer');
    $manifest = new TimestampManifest(sys_get_temp_dir() . '/scolta-translation-grant-' . uniqid(), new FilesystemDriver());
    $read = fn() => iterator_to_array($gatherer->gather('node', '', 'Test', NULL, $manifest), FALSE);
    $this->assertEqualsCanonicalizing(['en', 'ca'], array_column($read(), 'language'));
    $this->assertContainsOnlyInstancesOf(CachedContentReference::class, $read());

    $this->container->get('database')->delete('node_access')
      ->condition('nid', $node->id())->condition('langcode', 'ca')->execute();
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $this->assertSame(['en'], array_column($read(), 'language'));
  }

  /**
   * A plain build drops a removed translation.
   *
   * Removing a translation moves no surviving row's changed time.
   */
  public function testTranslationRemoved(): void {
    ConfigurableLanguage::createFromLangcode('ca')->save();
    $node = $this->node(['body' => ['value' => 'English body', 'format' => 'plain_text'], 'changed' => 2000]);
    $node->addTranslation('ca', [
      'title' => 'Catalan',
      'status' => 1,
      'changed' => 1000,
      'body' => ['value' => 'Catalan body', 'format' => 'plain_text'],
    ]);
    $node->save();
    $gatherer = $this->container->get('scolta.content_gatherer');
    $manifest = new TimestampManifest(sys_get_temp_dir() . '/scolta-translation-removed-' . uniqid(), new FilesystemDriver());
    $read = fn() => iterator_to_array($gatherer->gather('node', '', 'Test', NULL, $manifest), FALSE);
    $this->assertEqualsCanonicalizing(['en', 'ca'], array_column($read(), 'language'));

    $node = Node::load($node->id());
    $node->removeTranslation('ca');
    $node->save();
    $rows = $this->container->get('database')->select('node_field_data', 'n')
      ->fields('n', ['langcode', 'changed'])->condition('nid', $node->id())->execute()->fetchAllKeyed();
    $this->assertEquals(['en' => 2000], $rows, 'The surviving translation kept its changed time.');

    $this->assertSame(['en'], array_column($read(), 'language'));
  }

  /**
   * Both ways to read the manifest.
   */
  public static function gatherPaths(): array {
    return [[FALSE], [TRUE]];
  }

}
