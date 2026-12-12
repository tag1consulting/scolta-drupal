<?php

declare(strict_types=1);

namespace Drupal\Tests\scolta\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\scolta\Command\RequestBuildCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `scolta:request-build` queues one full rebuild, and only one.
 *
 * @group scolta
 */
class RequestBuildCommandKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'scolta'];

  /**
   * A second request while one is waiting adds nothing.
   */
  public function testOneWaitingRequestIsEnough(): void {
    $queue = \Drupal::queue('scolta_rebuild');
    $tester = new CommandTester(new RequestBuildCommand($this->container->get('queue')));
    $tester->execute([]);
    $tester->assertCommandIsSuccessful();
    $tester->execute([]);
    $this->assertStringContainsString('already waiting', $tester->getDisplay());
    $this->assertSame(1, $queue->numberOfItems());

    $item = $queue->claimItem();
    $this->assertNotFalse($item);
    $this->assertSame(['type' => 'request-build'], $item->data, 'A bare full-rebuild request, which the worker treats as untargeted');
  }

}
