<?php

declare(strict_types=1);

namespace Drupal\Tests\scolta\Kernel;

use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Tag1\Scolta\Index\TimestampManifest;
use Tag1\Scolta\Storage\FilesystemDriver;

/**
 * Cold and warm gather cost on a node_access corpus, run on demand.
 *
 * Skipped unless SCOLTA_BENCHMARK_NODES names a corpus size, because building
 * a few thousand nodes is too slow for every run. Appends a table to the file
 * SCOLTA_BENCHMARK_OUT names (the system temporary directory by default):
 * wall time, query count, the memory still held after each walk, and how much
 * of that the node access control handler's static cache was holding.
 *
 * SCOLTA_BENCHMARK_NODES=2000 phpunit --testsuite kernel
 *   --filter GatherBenchmarkKernelTest
 *
 * The warm query bound, the absence of loads and the access cache release are
 * also asserted, at a small size, by WarmGatherCostKernelTest, which runs in
 * the default kernel suite.
 *
 * @group scolta
 * @group scolta_benchmark
 */
class GatherBenchmarkKernelTest extends KernelTestBase {

  use ContentTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'scolta', 'node', 'field', 'filter', 'text', 'node_access_test',
  ];

  /**
   * Measure a cold walk, then a warm one against the manifest it wrote.
   */
  public function testColdAndWarmGather(): void {
    $count = (int) getenv('SCOLTA_BENCHMARK_NODES');
    if ($count < 1) {
      $this->markTestSkipped('Set SCOLTA_BENCHMARK_NODES to run the gather benchmark.');
    }

    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'scolta', 'field', 'node', 'filter']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    user_role_grant_permissions('anonymous', ['access content']);
    $this->createContentType(['type' => 'article']);
    $this->container->get('database')->delete('node_access')->condition('nid', 0)->execute();

    for ($i = 1; $i <= $count; $i++) {
      Node::create([
        'type' => 'article',
        'uid' => 0,
        'title' => "Article $i",
        'status' => 1,
        'body' => ['value' => "Plain body text for article number $i.", 'format' => 'plain_text'],
      ])->save();
    }
    $this->container->get('entity.memory_cache')->deleteAll();
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();

    $dir = sys_get_temp_dir() . '/scolta-bench-' . uniqid();
    $rows = [];
    foreach (['cold', 'warm'] as $pass) {
      $manifest = new TimestampManifest($dir, new FilesystemDriver());
      [$items, $row] = $this->measure(fn() => $this->container->get('scolta.content_gatherer')->gather('node', '', 'Bench', NULL, $manifest));
      $manifest->pruneAndSave();
      $this->assertSame($count, $items, "The $pass walk yields one page per node.");
      $rows[$pass] = $row;
    }

    $driver = Database::getConnection()->driver();
    $out = sprintf("\n%d nodes (%s)\n| pass | wall ms | queries | KB held | KB in access cache |\n|---|---|---|---|---|\n", $count, $driver);
    foreach ($rows as $pass => $row) {
      $out .= sprintf("| %s | %.0f | %d | %d | %d |\n", $pass, ...$row);
    }
    file_put_contents(getenv('SCOLTA_BENCHMARK_OUT') ?: sys_get_temp_dir() . '/scolta-benchmark.md', $out, FILE_APPEND);
  }

  /**
   * Walk a gather generator to its end and measure it.
   *
   * @return array{0: int, 1: array{0: float, 1: int, 2: int, 3: int}}
   *   Items yielded, and wall time in ms, queries run, KB still held and KB
   *   of that the node access control handler's static cache held.
   */
  private function measure(callable $walk): array {
    gc_collect_cycles();
    $before = memory_get_usage();
    $key = 'scolta_bench_' . uniqid();
    Database::startLog($key);
    $start = hrtime(TRUE);
    $items = 0;
    foreach ($walk() as $item) {
      $items++;
    }
    unset($item);
    $ms = (hrtime(TRUE) - $start) / 1e6;
    $queries = count(Database::getLog($key));
    gc_collect_cycles();
    $after = memory_get_usage();
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    gc_collect_cycles();
    return [$items, [$ms, $queries, intdiv($after - $before, 1024), intdiv($after - memory_get_usage(), 1024)]];
  }

}
