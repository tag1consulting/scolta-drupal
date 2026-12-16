<?php

declare(strict_types=1);

namespace Drupal\Tests\scolta\Kernel;

use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\scolta\Service\ScoltaContentGatherer;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Tag1\Scolta\Index\CachedContentReference;
use Tag1\Scolta\Index\TimestampManifest;
use Tag1\Scolta\Storage\FilesystemDriver;

/**
 * A warm walk costs a constant number of queries per ID page, loads nothing.
 *
 * A cold walk also releases the access results it cached.
 *
 * Unchanged entities the access checked ID filter still returns are served
 * from the timestamp manifest. Loading and rendering them again on every
 * build made a warm build over 2,000 nodes cost 6,021 queries instead of 21.
 *
 * @group scolta
 */
class WarmGatherCostKernelTest extends KernelTestBase {

  use ContentTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'scolta', 'node', 'field', 'filter', 'text', 'taxonomy',
    'node_access_test', 'scolta_access_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'scolta', 'field', 'node', 'filter']);
    user_role_grant_permissions('anonymous', ['access content']);
    $this->createContentType(['type' => 'article']);
    $this->container->get('database')->delete('node_access')->condition('nid', 0)->execute();
  }

  /**
   * Both walks over unchanged nodes, measured after a cold one primed them.
   */
  public function testWarmWalkQueriesPerPageAndLoadsNothing(): void {
    $pageSize = (new \ReflectionClassConstant(ScoltaContentGatherer::class, 'ID_PAGE_SIZE'))->getValue();
    // Three ID pages, the last one partial.
    $count = 2 * $pageSize + 50;
    $pages = 3;
    $ids = [];
    for ($i = 1; $i <= $count; $i++) {
      $node = Node::create([
        'type' => 'article',
        'uid' => 0,
        'title' => "Article $i",
        'status' => 1,
        'body' => ['value' => "Body of article $i.", 'format' => 'plain_text'],
      ]);
      $node->save();
      $ids[] = $node->id();
    }

    $dir = sys_get_temp_dir() . '/scolta-warm-' . uniqid();
    $gatherer = $this->container->get('scolta.content_gatherer');
    $manifest = new TimestampManifest($dir, new FilesystemDriver());
    $this->assertCount($count, iterator_to_array($gatherer->gather('node', '', 'Test', NULL, $manifest), FALSE));
    $manifest->pruneAndSave();
    // The cold walk checked view access on every node, and the handler keeps
    // one result per translation checked unless it is released (2.9 MB after
    // 2,000 nodes).
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler('node');
    $this->assertSame([], (new \ReflectionProperty($handler, 'accessCache'))->getValue($handler), 'The cold walk released the access results it cached.');

    $walks = [
      // Per ID page: the keyset ID query, the access checked IN query and the
      // timestamp SELECT, plus one ID query that finds the end.
      'gather' => [fn(TimestampManifest $m) => $gatherer->gather('node', '', 'Test', NULL, $m), 3 * $pages + 1],
      // Per ID page: the access checked IN query and the timestamp SELECT.
      'gatherByIds' => [fn(TimestampManifest $m) => $gatherer->gatherByIds('node', $ids, 'Test', $m), 2 * $pages],
    ];
    foreach ($walks as $label => [$walk, $perPage]) {
      // A new build reads the manifest back from disk.
      $manifest = new TimestampManifest($dir, new FilesystemDriver());
      $this->container->get('entity.memory_cache')->deleteAll();
      $loaded = &drupal_static('scolta_access_test_entity_load', []);
      $loaded = [];

      Database::startLog($label);
      $items = iterator_to_array($walk($manifest), FALSE);
      $queries = count(Database::getLog($label));

      $this->assertCount($count, $items, $label);
      $this->assertContainsOnlyInstancesOf(CachedContentReference::class, $items, $label);
      $this->assertSame([], $loaded, "$label loaded no entity.");
      // Reading the access fingerprint is a constant on top: the anonymous
      // role, from the config cache.
      $this->assertLessThanOrEqual($perPage + 2, $queries, "$label: $queries queries for $count unchanged nodes.");
    }
  }

}
