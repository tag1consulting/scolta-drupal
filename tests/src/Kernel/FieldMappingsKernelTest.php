<?php

declare(strict_types=1);

namespace Drupal\Tests\scolta\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Drupal\Tests\node\Traits\NodeCreationTrait;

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
   * Tests reference labels and list keys in field delta order.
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

    foreach (['field_colors' => -1, 'field_primary' => 1, 'field_sizes' => -1] as $name => $cardinality) {
      $storage = FieldStorageConfig::create([
        'entity_type' => 'node',
        'field_name' => $name,
        'cardinality' => $cardinality,
        'type' => $name === 'field_sizes' ? 'list_string' : 'entity_reference',
        'settings' => $name === 'field_sizes'
          ? ['allowed_values' => ['small' => 'Small', 'large' => 'Large']]
          : ['target_type' => 'taxonomy_term'],
      ]);
      $storage->save();
      FieldConfig::create(['field_storage' => $storage, 'bundle' => 'article'])->save();
    }

    $this->config('scolta.settings')->set('field_mappings', [
      'filters' => ['field_colors' => 'colors', 'field_sizes' => 'sizes', 'field_primary' => 'primary'],
      'sortable' => ['field_primary' => 'primary', 'field_colors' => 'colors'],
    ])->save();
    $this->createNode([
      'type' => 'article',
      'body' => ['value' => 'Body text long enough to be indexed by the gatherer.', 'format' => 'plain_text'],
      'status' => 1,
      'field_colors' => [$red->id(), $blue->id(), $red->id()],
      'field_primary' => $blue->id(),
      'field_sizes' => ['large', 'small'],
    ]);

    $items = iterator_to_array($this->container->get('scolta.content_gatherer')->gather('node', '', 'Test site'), FALSE);
    $this->assertCount(1, $items);
    $this->assertSame(['red', 'blue'], $items[0]->filters['colors']);
    $this->assertSame(['large', 'small'], $items[0]->filters['sizes']);
    $this->assertSame('blue', $items[0]->filters['primary']);
    $this->assertSame('blue', $items[0]->sortable['primary']);
    $this->assertSame('red', $items[0]->sortable['colors']);
  }

}
