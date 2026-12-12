<?php

declare(strict_types=1);

namespace Drupal\Tests\scolta\Kernel;

use Composer\Autoload\ClassLoader;
use Drupal\Core\DependencyInjection\Compiler\ConsoleCompilerPass;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Yaml\Yaml;

/**
 * Drupal's `dr` discovers Scolta's commands and runs them.
 *
 * The other command tests build each command by hand; this one goes through
 * the real application, so it proves the discovery and the autowiring of
 * every constructor (the #[Autowire] service names included). Core gained
 * module command discovery in 11.4; on an earlier core there is nothing to
 * test.
 *
 * @group scolta
 * @runTestsInSeparateProcesses
 */
class DrApplicationKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'scolta'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!class_exists(ConsoleCompilerPass::class)) {
      $this->markTestSkipped('This core has no `dr` command discovery.');
    }
    $this->installConfig(['scolta']);
  }

  /**
   * Every command is listed under its name and alias, and status runs.
   */
  public function testCommandsAreDiscoveredAndRun(): void {
    $tester = $this->applicationTester();
    $this->assertSame(Command::SUCCESS, $tester->run(['command' => 'list', 'namespace' => 'scolta', '--raw' => TRUE]));
    $listed = array_map(fn(string $line): string => strtok($line, ' '), array_filter(explode("\n", $tester->getDisplay())));
    $this->assertSame([
      'scolta:build',
      'scolta:check-setup',
      'scolta:cleanup',
      'scolta:clear-cache',
      'scolta:finalize',
      'scolta:inspect',
      'scolta:reindex',
      'scolta:request-build',
      'scolta:status',
    ], $listed);

    $tester = $this->applicationTester();
    $this->assertSame(Command::SUCCESS, $tester->run(['command' => 'sst']));
    $status = Yaml::parse($tester->getDisplay());
    $this->assertSame(['build_directory', 'build', 'pagefind_index', 'ai_provider'], array_keys($status));
    $this->assertFalse($status['pagefind_index']['built']);
  }

  /**
   * The `dr` application, set up to run against this test's site.
   */
  private function applicationTester(): ApplicationTester {
    $dr = dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/bin/dr';
    $application = (include $dr)([
      'kernel.environment' => 'testing',
      'kernel.allow_dumping' => FALSE,
    ]);
    $application->setAutoExit(FALSE);
    return new ApplicationTester($application);
  }

}
