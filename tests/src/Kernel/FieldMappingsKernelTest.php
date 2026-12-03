<?php

declare(strict_types=1);

namespace Drupal\Tests\scolta\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\scolta\Service\ScoltaContentGatherer;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\Tests\node\Traits\NodeCreationTrait;
use Tag1\Scolta\Index\CachedContentReference;
use Tag1\Scolta\Index\TimestampManifest;
use Tag1\Scolta\Storage\FilesystemDriver;

/**
 * Tests the filter and sortable dimensions on gathered content.
 *
 * @group scolta
 */
class FieldMappingsKernelTest extends KernelTestBase {

  use ContentTypeCreationTrait;
  use NodeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'scolta', 'node', 'field', 'filter', 'text', 'options', 'taxonomy'];

  /**
   * Tests reference labels, list keys, and numeric values in field delta order.
   */
  public function testMappedValues(): void {
    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['system', 'scolta', 'field', 'node', 'filter']);
    $this->installSchema('node', ['node_access']);
    $this->createContentType(['type' => 'article']);
    Vocabulary::create(['vid' => 'colors', 'name' => 'Colors'])->save();
    $red = Term::create(['vid' => 'colors', 'name' => 'red']);
    $red->save();
    $blue = Term::create(['vid' => 'colors', 'name' => 'blue']);
    $blue->save();

    $referenceSettings = ['target_type' => 'taxonomy_term'];
    $fields = [
      'field_colors' => ['entity_reference', -1, $referenceSettings],
      'field_primary' => ['entity_reference', 1, $referenceSettings],
      'field_sizes' => ['list_string', -1, ['allowed_values' => ['small' => 'Small', 'large' => 'Large']]],
      'field_counts' => ['integer', -1, []],
      'field_prices' => ['decimal', -1, []],
    ];
    foreach ($fields as $name => [$type, $cardinality, $settings]) {
      $storage = FieldStorageConfig::create([
        'entity_type' => 'node',
        'field_name' => $name,
        'cardinality' => $cardinality,
        'type' => $type,
        'settings' => $settings,
      ]);
      $storage->save();
      FieldConfig::create(['field_storage' => $storage, 'bundle' => 'article'])->save();
    }

    $this->config('scolta.settings')->set('field_mappings', [
      'filters' => [
        'field_colors' => 'colors',
        'field_sizes' => 'sizes',
        'field_primary' => 'primary',
        'field_counts' => 'counts',
        'field_prices' => 'prices',
      ],
      'sortable' => ['field_primary' => 'primary', 'field_colors' => 'colors'],
    ])->save();
    $this->createNode([
      'type' => 'article',
      'body' => ['value' => 'Body text long enough to be indexed by the gatherer.', 'format' => 'plain_text'],
      'status' => 1,
      'field_colors' => [$red->id(), $blue->id(), $red->id()],
      'field_primary' => $blue->id(),
      'field_sizes' => ['large', 'small'],
      'field_counts' => ['7', '0'],
      'field_prices' => ['2.75', '1.50'],
    ]);

    $items = iterator_to_array($this->container->get('scolta.content_gatherer')->gather('node', '', 'Test site'), FALSE);
    $this->assertCount(1, $items);
    $this->assertSame(['red', 'blue'], $items[0]->filters['colors']);
    $this->assertSame(['large', 'small'], $items[0]->filters['sizes']);
    $this->assertSame([7, 0], $items[0]->filters['counts']);
    $this->assertSame([2.75, 1.5], $items[0]->filters['prices']);
    $this->assertSame('blue', $items[0]->filters['primary']);
    $this->assertSame('blue', $items[0]->sortable['primary']);
    $this->assertSame('red', $items[0]->sortable['colors']);
  }

  /**
   * Tests that the update hook queues a forced full rebuild.
   *
   * Indexes built before multi value filters were split hold the joined value,
   * and only a forced build regathers entities the manifest considers current.
   */
  public function testUpdateHookQueuesForcedRebuild(): void {
    $queue = $this->container->get('queue')->get('scolta_rebuild');
    $queue->deleteQueue();

    $this->container->get('module_handler')->loadInclude('scolta', 'install');
    $message = (string) scolta_update_10014();

    $this->assertSame(1, $queue->numberOfItems());
    $item = $queue->claimItem();
    $this->assertSame(['type' => 'scolta_update_10014', 'force' => TRUE], $item->data);
    $this->assertStringContainsString('drush queue:run scolta_rebuild', $message);
  }

  /**
   * Tests that only a forced gather replaces a joined value the manifest holds.
   *
   * An index built before multi value filters were split recorded "red, blue"
   * in the timestamp manifest. An unchanged entity keeps that value on an
   * ordinary gather, which is why the update hook queues a forced rebuild.
   */
  public function testForcedGatherReplacesAJoinedValueTheManifestHolds(): void {
    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['system', 'scolta', 'field', 'node', 'filter']);
    $this->installSchema('node', ['node_access']);
    $this->createContentType(['type' => 'article']);
    Vocabulary::create(['vid' => 'colors', 'name' => 'Colors'])->save();
    $red = Term::create(['vid' => 'colors', 'name' => 'red']);
    $red->save();
    $blue = Term::create(['vid' => 'colors', 'name' => 'blue']);
    $blue->save();
    $storage = FieldStorageConfig::create([
      'entity_type' => 'node',
      'field_name' => 'field_colors',
      'cardinality' => -1,
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
    ]);
    $storage->save();
    FieldConfig::create(['field_storage' => $storage, 'bundle' => 'article'])->save();
    $this->config('scolta.settings')->set('field_mappings', [
      'filters' => ['field_colors' => 'colors'],
      'sortable' => [],
    ])->save();
    $node = $this->createNode([
      'type' => 'article',
      'body' => ['value' => 'Body text long enough to be indexed by the gatherer.', 'format' => 'plain_text'],
      'status' => 1,
      'field_colors' => [$red->id(), $blue->id()],
    ]);

    // Nothing is saved, so the directory is never written to.
    $manifest = new TimestampManifest(sys_get_temp_dir() . '/scolta-manifest-' . bin2hex(random_bytes(4)), new FilesystemDriver());
    $manifest->put('node:' . $node->id(), (int) $node->getChangedTime(), [
      [
        'hash' => 'old',
        'id' => 'node-' . $node->id(),
        'url' => '/node/' . $node->id(),
        'date' => '',
        'siteName' => 'Test site',
        'language' => 'en',
        'filters' => ['colors' => 'red, blue'],
        'sortable' => [],
        'metadata' => [],
      ],
    ]);
    $gatherer = $this->container->get('scolta.content_gatherer');
    $this->assertInstanceOf(ScoltaContentGatherer::class, $gatherer);

    $cached = iterator_to_array($gatherer->gather('node', '', 'Test site', NULL, $manifest), FALSE);
    $this->assertCount(1, $cached);
    $this->assertInstanceOf(CachedContentReference::class, $cached[0]);
    $this->assertSame('red, blue', $cached[0]->filters['colors']);

    $forced = iterator_to_array($gatherer->gather('node', '', 'Test site', NULL, $manifest, TRUE), FALSE);
    $this->assertCount(1, $forced);
    $this->assertNotInstanceOf(CachedContentReference::class, $forced[0]);
    $this->assertSame(['red', 'blue'], $forced[0]->filters['colors']);
  }

}
