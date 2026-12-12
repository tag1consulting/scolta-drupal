<?php

declare(strict_types=1);

namespace Drupal\Tests\scolta\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\scolta\Command\ReindexCommand;
use Drupal\Tests\node\Traits\ContentTypeCreationTrait;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The CLI half of `scolta:reindex`.
 *
 * The queueing itself is ScoltaReindexer's, covered by
 * ScoltaReindexerKernelTest. What is left here is what only the command does:
 * validating the entity type and bundle, and resolving an omitted --ids to
 * every published entity of a bundle.
 *
 * @group scolta
 */
class ReindexCommandKernelTest extends KernelTestBase {

  use ContentTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'scolta', 'node', 'filter', 'field', 'text',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'scolta', 'field', 'node', 'filter']);

    $this->createContentType(['type' => 'article']);
  }

  /**
   * An omitted --ids reindexes every published entity of the bundle.
   */
  public function testBundleTargetsEveryPublishedEntity(): void {
    for ($i = 0; $i < 3; $i++) {
      Node::create(['type' => 'article', 'title' => 'Article ' . $i, 'status' => 1])->save();
    }
    Node::create(['type' => 'article', 'title' => 'Draft', 'status' => 0])->save();
    // Each save queued an incremental update of its own; only what the
    // command queues is under test here.
    \Drupal::queue('scolta_rebuild')->deleteQueue();

    $this->tester()->execute(['entity-type' => 'node', 'bundle' => 'article']);

    $this->assertSame(3, \Drupal::queue('scolta_rebuild')->numberOfItems(),
      'Only the published articles are queued');
  }

  /**
   * An entity type or bundle Scolta does not index is refused.
   */
  public function testUnknownEntityTypeAndBundleAreRefused(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('is not indexed by Scolta');
    $this->tester()->execute(['entity-type' => 'taxonomy_term']);
  }

  /**
   * A tester for the command, wired from the container.
   */
  protected function tester(): CommandTester {
    return new CommandTester(new ReindexCommand(
      $this->container->get('scolta.content_gatherer'),
      $this->container->get('scolta.reindexer'),
    ));
  }

}
