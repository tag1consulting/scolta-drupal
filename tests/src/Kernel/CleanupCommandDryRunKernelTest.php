<?php

declare(strict_types=1);

namespace Drupal\Tests\scolta\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\scolta\Command\CleanupCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `scolta:cleanup --dry-run` changes nothing on disk.
 *
 * A `.scolta-old` left by an interrupted swap is retired into trash before the
 * command decides what to delete, and retiring renames the directory — so a
 * dry run, whose own option text promises "without deleting anything", moved a
 * directory every time it ran. The rename is now held back and the directory
 * is reported as pending instead.
 *
 * The command object is built from container services and driven through a
 * CommandTester. The output dir is
 * a real temp path rather than public://, because KernelTestBase mounts
 * public:// on vfsStream and scolta-php's FilesystemDriver rejects a path with
 * a scheme in it outright.
 *
 * @group scolta
 */
class CleanupCommandDryRunKernelTest extends KernelTestBase {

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

    $this->outputDir = sys_get_temp_dir() . '/scolta-dry-run-test-' . uniqid();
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
   * Creates a `.scolta-old` corpse with one fragment inside it.
   */
  private function makeOldDir(): string {
    $oldDir = $this->outputDir . '/.scolta-old';
    mkdir($oldDir . '/fragment', 0755, TRUE);
    file_put_contents($oldDir . '/fragment/stale.pf_fragment', 'x');
    return $oldDir;
  }

  /**
   * Every `.scolta-trash-*` directory currently under the output dir.
   */
  private function trashDirs(): array {
    return glob($this->outputDir . '/.scolta-trash-*') ?: [];
  }

  /**
   * A dry run leaves `.scolta-old` where it found it, and says so.
   */
  public function testDryRunDoesNotRetireTheOldDirectory(): void {
    $oldDir = $this->makeOldDir();

    $tester = $this->tester();
    $tester->execute(['--dry-run' => TRUE]);

    $this->assertFileExists($oldDir . '/fragment/stale.pf_fragment',
      '--dry-run must not rename .scolta-old into trash.');
    $this->assertSame([], $this->trashDirs(),
      '--dry-run must not create a trash directory.');
    $this->assertStringContainsString($oldDir, $tester->getDisplay(),
      'A directory a real run would delete must appear in the dry run listing.');
  }

  /**
   * A real run still retires `.scolta-old` and deletes it.
   */
  public function testRealRunRetiresAndDeletesTheOldDirectory(): void {
    $oldDir = $this->makeOldDir();

    $this->tester()->execute([]);

    $this->assertDirectoryDoesNotExist($oldDir);
    $this->assertSame([], $this->trashDirs());
  }

}
