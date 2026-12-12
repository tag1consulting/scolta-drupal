<?php

declare(strict_types=1);

namespace Drupal\Tests\scolta\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\scolta\Command\CleanupCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `scolta:cleanup` refuses to run when it cannot resolve its output directory.
 *
 * The command resolves pagefind.output_dir through the stream wrapper manager,
 * and that resolution can fail — a private:// directory on a site with no
 * private file system is the everyday case. It used to hand the unresolved URI
 * to RetiredIndexTrash anyway and die on scolta-php's `Stream wrappers are not
 * allowed in file paths`, which names neither the setting nor its value.
 *
 * The command object is built from container services and driven through a
 * CommandTester, so this needs a
 * real container and a writable directory and nothing more. That directory is
 * a real temp path rather than public://, because KernelTestBase mounts
 * public:// on vfsStream and scolta-php's FilesystemDriver rejects a path with
 * a scheme in it outright.
 *
 * @group scolta
 */
class CleanupCommandPathResolutionKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'scolta'];

  /**
   * A real filesystem directory standing in for the published index location.
   *
   * @var string
   */
  private string $outputDir;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['scolta']);

    $this->outputDir = sys_get_temp_dir() . '/scolta-cleanup-test-' . uniqid();
    mkdir($this->outputDir, 0755, TRUE);
    $this->config('scolta.settings')
      ->set('pagefind.output_dir', $this->outputDir)
      ->save();

  }

  /**
   * A tester for the command, wired from the container.
   */
  private function tester(): CommandTester {
    return new CommandTester(new CleanupCommand(
      \Drupal::service('config.factory'),
      \Drupal::service('scolta.index_build_runner'),
      \Drupal::service('logger.channel.scolta'),
    ));
  }

  /**
   * An output dir that cannot be resolved fails the command, loudly.
   */
  public function testUnresolvableOutputDirFailsInsteadOfReportingSuccess(): void {
    // KernelTestBase configures no private file system, so private:// has no
    // real path to resolve to and resolvePath() hands back the URI it got.
    $this->config('scolta.settings')
      ->set('pagefind.output_dir', 'private://scolta-pagefind')
      ->save();

    $tester = $this->tester();
    try {
      $tester->execute([]);
      $this->fail('The command must not return normally when the output dir cannot be resolved.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString('private://scolta-pagefind', $e->getMessage());
    }

    $this->assertSame('', $tester->getDisplay(),
      'A command that cannot resolve its output dir must not report an outcome it never reached.');
  }

  /**
   * A resolvable output dir still sweeps its trash.
   */
  public function testResolvableOutputDirStillDeletesTrash(): void {
    $trashDir = $this->outputDir . '/.scolta-trash-crashed';
    mkdir($trashDir . '/fragment', 0755, TRUE);
    file_put_contents($trashDir . '/fragment/stale.pf_fragment', 'x');

    $this->tester()->execute([]);

    $this->assertDirectoryDoesNotExist($trashDir);
  }

}
