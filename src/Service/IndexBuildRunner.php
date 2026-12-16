<?php

declare(strict_types=1);

namespace Drupal\scolta\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Consolidation\SiteProcess\ProcessBase;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drush\Drush;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Process\PhpSubprocess;
use Symfony\Component\Process\Process;
use Tag1\Scolta\Config\MemoryBudgetConfig;
use Tag1\Scolta\Export\ContentExporter;
use Tag1\Scolta\Index\BuildIntent;
use Tag1\Scolta\Index\BuildState;
use Tag1\Scolta\Index\IndexBuildOrchestrator;
use Tag1\Scolta\Index\MemoryBudget;
use Tag1\Scolta\Index\ProgressReporterInterface;
use Tag1\Scolta\Index\ResumeChainPolicy;
use Tag1\Scolta\Index\ResumeChainRunner;
use Tag1\Scolta\Index\StatusReport;

/**
 * The build path the scolta:build command and the rebuild queue worker share.
 *
 * Both drivers resolve the same config into the same directories and memory
 * budget, stream the same gatherer through the same orchestrator, and carry a
 * memory-yielded build to its end by running `scolta:build --resume` child
 * processes under the same command-line tool, Drush or `dr`. Each used to
 * hold its own copy of all of that, so a fix to one lagged in the other. What
 * stays with the driver is what differs: the queue worker's lock, debounce and
 * marker bookkeeping, and the command's scoping options and operator-facing
 * messages.
 *
 * @since 1.4.1
 * @stability experimental
 */
class IndexBuildRunner {

  /**
   * The Drupal lock the queue worker holds around a build.
   */
  public const LOCK_NAME = 'scolta_build';

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly FileSystemInterface $fileSystem,
    protected readonly StreamWrapperManagerInterface $streamWrapperManager,
    protected readonly ScoltaContentGatherer $contentGatherer,
  ) {}

  /**
   * The entity types a build walks: a comma-separated override, else config.
   *
   * @return string[]
   *   Entity type IDs, in walk order.
   */
  public function entityTypes(string $override = ''): array {
    $types = array_values(array_filter(array_map('trim', explode(',', $override))));
    return $types ?: array_keys($this->contentGatherer->entityTypes());
  }

  /**
   * The memory budget: CLI values first, scolta.settings for whatever is unset.
   */
  public function memoryBudget(?string $budgetOption = NULL, ?string $chunkSizeOption = NULL): MemoryBudget {
    $config = $this->configFactory->get('scolta.settings');
    return MemoryBudgetConfig::fromCliAndConfig($budgetOption, $chunkSizeOption, fn() => [
      'profile' => $config->get('memory_budget.profile') ?? 'conservative',
      'chunk_size' => $config->get('memory_budget.chunk_size'),
    ]);
  }

  /**
   * The site name recorded on each indexed page.
   */
  public function siteName(): string {
    return $this->configFactory->get('scolta.settings')->get('site_name')
      ?: ($this->configFactory->get('system.site')->get('name') ?? '');
  }

  /**
   * The stemming language.
   */
  public function language(): string {
    return $this->configFactory->get('scolta.settings')->get('ai_languages')[0] ?? 'en';
  }

  /**
   * The resolved index output directory, created if missing.
   *
   * @throws \RuntimeException
   *   When the directory cannot be created.
   */
  public function outputDir(): string {
    $dir = $this->resolvePath($this->configFactory->get('scolta.settings')->get('pagefind.output_dir') ?? 'public://scolta-pagefind');
    $this->ensureDir($dir, 'output');
    return $dir;
  }

  /**
   * The resolved build state directory, created and format-marked.
   *
   * @throws \RuntimeException
   *   When the directory cannot be created.
   *
   * @see self::buildDir()
   */
  public function stateDir(?LoggerInterface $logger = NULL): string {
    $dir = $this->buildDir($logger);
    $this->ensureDir($dir, 'state');
    scolta_mark_state_format($dir);
    return $dir;
  }

  /**
   * The resolved build state directory, without creating it.
   *
   * Falls back to public://scolta-build when the configured directory uses
   * private:// and no private file system is configured. The default matches
   * config/install/scolta.settings.yml; the command and the worker once
   * defaulted differently and rebuilt from scratch in turn, each blind to the
   * other's manifest.
   *
   * @since 2.0.0
   * @stability experimental
   */
  public function buildDir(?LoggerInterface $logger = NULL): string {
    $uri = $this->configFactory->get('scolta.settings')->get('pagefind.build_dir') ?? 'public://scolta-build';
    $dir = $this->resolvePath($uri);
    if ($dir === $uri && str_starts_with($uri, 'private://')) {
      $logger?->notice('Private file system not configured; using public://scolta-build for index storage.');
      $publicBase = $this->resolvePath('public://');
      if ($publicBase !== 'public://') {
        $dir = $publicBase . '/scolta-build';
      }
    }
    return $dir;
  }

  /**
   * Resolve a stream-wrapper URI or plain path to an absolute filesystem path.
   */
  public function resolvePath(string $uri): string {
    if (!str_contains($uri, '://')) {
      return $uri;
    }
    try {
      $wrapper = $this->streamWrapperManager->getViaUri($uri);
      return ($wrapper && ($path = $wrapper->realpath())) ? $path : $uri;
    }
    catch (\Throwable) {
      return $uri;
    }
  }

  /**
   * Stream the corpus through one build segment.
   *
   * Content goes one entity at a time through the shared gatherer —
   * translations, text-format rendering, field mappings and the alter hook
   * all apply — with no eager load of the corpus. One timestamp manifest
   * serves both stages: the gatherer reads it to skip unchanged entities and
   * records what it loads, and the exporter records the bodies it drops for
   * being too short to index.
   *
   * The skip keeps the anonymous access guarantee because the gatherer checks
   * access as anonymous before reusing anything, by the ID query and by each
   * recorded translation's own grant rows, so a node grant row change applies
   * on a plain build, and because each manifest entry records an access
   * fingerprint of the anonymous role's permissions and the installed
   * modules, so a change to either re-renders every entity as $force would.
   * An access hook or field access change with no save, no grant row change
   * and no permission or module change reaches unchanged entities only when
   * $force is set.
   *
   * @param \Tag1\Scolta\Index\IndexBuildOrchestrator $orchestrator
   *   The orchestrator for the state and output directories.
   * @param \Tag1\Scolta\Index\BuildIntent $intent
   *   Fresh, restart or resume.
   * @param string[] $entityTypes
   *   The entity types to walk, in order.
   * @param array<string, int> $cursors
   *   Entity type ID => the entity ID to resume that type's walk at.
   * @param \Psr\Log\LoggerInterface $logger
   *   Where the orchestrator reports.
   * @param \Tag1\Scolta\Index\ProgressReporterInterface $reporter
   *   Progress sink; the worker's renews its lock at every chunk boundary.
   * @param string $bundle
   *   Scope the walk to one bundle, or '' for all.
   * @param string[]|null $entityIds
   *   Scope the walk to these IDs of $entityTypes[0], or NULL for no scoping.
   * @param bool $force
   *   Reload every entity, trusting nothing cached.
   */
  public function runSegment(IndexBuildOrchestrator $orchestrator, BuildIntent $intent, array $entityTypes, array $cursors, LoggerInterface $logger, ProgressReporterInterface $reporter, string $bundle = '', ?array $entityIds = NULL, bool $force = FALSE): StatusReport {
    $siteName = $this->siteName();
    $tsManifest = $orchestrator->getTimestampManifest();
    $exporter = new ContentExporter();

    if ($entityIds !== NULL) {
      // Same inclusive resume boundary as the corpus walk: gatherByIds() has
      // no cursor, so the ID list itself is trimmed to it. The boundary entity
      // stays in because only some of its translations may have committed;
      // the orchestrator drops the ones already indexed.
      $resumeFromId = $cursors[$entityTypes[0]] ?? NULL;
      if ($resumeFromId !== NULL) {
        $entityIds = array_values(array_filter($entityIds, fn($id) => (int) $id >= $resumeFromId));
      }
      $source = $this->contentGatherer->gatherByIds($entityTypes[0], $entityIds, $siteName, $tsManifest, $force);
    }
    else {
      $source = (function () use ($entityTypes, $bundle, $siteName, $cursors, $tsManifest, $force) {
        foreach ($entityTypes as $type) {
          yield from $this->contentGatherer->gather($type, $bundle, $siteName, $cursors[$type] ?? NULL, $tsManifest, $force);
        }
      })();
    }

    return $orchestrator->build($intent, $exporter->filterItems($source, $tsManifest), $logger, $reporter, force: $force);
  }

  /**
   * Where a resumed build restarts its walk, per entity type.
   *
   * The ledger knows exactly which pages this build has committed, so the
   * cursors come from real content IDs rather than from pages_processed,
   * which counts pages against a walk over entities. A type with no cursor
   * was not reached before the interruption and is walked from its first row.
   *
   * @return array<string, int>
   *   Entity type ID => entity ID.
   */
  public function resumeCursors(IndexBuildOrchestrator $orchestrator): array {
    return ScoltaContentGatherer::resumeCursors($orchestrator->pageTableLedger()->seenIdsThisBuild());
  }

  /**
   * The policy deciding whether a failed segment is resumed or ends the build.
   */
  public function policy(): ResumeChainPolicy {
    return new ResumeChainPolicy(ini_get('memory_limit') ?: NULL);
  }

  /**
   * Carry a memory-yielded build to its end, one fresh process per segment.
   *
   * A second segment in the heap the first one fragmented is judged a stall,
   * so each segment is a child `scolta:build --resume`.
   * The loop itself is scolta-php's ResumeChainRunner; this supplies the
   * options and hands each segment to the runner the caller passes in.
   *
   * @param \Tag1\Scolta\Index\BuildState $state
   *   The state directory the build runs against.
   * @param \Tag1\Scolta\Index\StatusReport $yielded
   *   The memory-aborted report of the segment that ran in this process.
   * @param \Tag1\Scolta\Index\MemoryBudget $budget
   *   Passed to each segment as --memory-budget.
   * @param \Psr\Log\LoggerInterface $logger
   *   Receives the chain's notices.
   * @param callable(array<string, mixed>, array<string, string>): int $runChild
   *   Runs one `scolta:build` child with the given options and environment
   *   variables and returns its exit code; see runCommand(). A seam for tests.
   * @param array<string, mixed> $extraOptions
   *   Options every segment must repeat (scope, --force …).
   *
   * @return \Tag1\Scolta\Index\StatusReport
   *   Success once a segment exits 0; otherwise the policy's reason to stop.
   */
  public function resumeChain(BuildState $state, StatusReport $yielded, MemoryBudget $budget, LoggerInterface $logger, callable $runChild, array $extraOptions = []): StatusReport {
    $options = $extraOptions + [
      'resume' => TRUE,
      'memory-budget' => round($budget->totalBudgetBytes() / 1_048_576) . 'M',
    ];
    $runner = new ResumeChainRunner($state, $this->policy(), fn(array $env): int => $runChild($options, $env), $logger);
    return $runner->run($yielded);
  }

  /**
   * Run a Scolta command against this site in the foreground; return its code.
   *
   * The child runs under the same command-line tool as this process: Drush
   * when Drush is running, otherwise the script this process was started as
   * (Drupal's `dr`), with the same --url.
   *
   * @param string $command
   *   The command name, e.g. scolta:build.
   * @param array<string, mixed> $options
   *   Its options; TRUE renders as a bare flag, FALSE and NULL are omitted.
   * @param array<string, string> $env
   *   Environment variables to set for the child.
   * @param callable|null $keepAlive
   *   Called about every 30 seconds while the child runs, whether or not it
   *   printed anything; the queue worker renews its lock here.
   *
   * @throws \RuntimeException
   *   When this process has no command line to launch a child from, as in a
   *   web request.
   *
   * @since 2.0.0
   * @stability experimental
   */
  public function runCommand(string $command, array $options, array $env, ?callable $keepAlive = NULL): int {
    $process = $this->process($command, $options);
    $process->setTimeout(NULL);
    $process->setEnv($env);
    // The child's output reaches this process's output as it is produced —
    // an operator's terminal, or the cron mail of a `queue:run` tick.
    $process->start($process instanceof ProcessBase ? $process->showRealtime() : static function (string $type, string $buffer): void {
      fwrite($type === Process::ERR ? \STDERR : \STDOUT, $buffer);
    });
    return $this->wait($process, $keepAlive);
  }

  /**
   * The child process for a command against this site, not yet started.
   *
   * A seam: a kernel test substitutes a shell command, since a real child
   * would run against the wrong database.
   *
   * @throws \RuntimeException
   *   When there is no command line to launch the child from.
   */
  protected function process(string $command, array $options): Process {
    // Drush::drush() knows how to launch another Drush command — the same
    // binary, root, URI and site alias as the running one.
    if (class_exists(Drush::class) && Drush::hasContainer()) {
      return Drush::drush(Drush::aliasManager()->getSelf(), $command, [], $options);
    }

    if (\PHP_SAPI !== 'cli') {
      throw new \RuntimeException(sprintf('%s needs a command-line process to run in, and this is not one.', $command));
    }
    // A separate process, not Application::doRun(): the point of the child is
    // a fresh heap. PhpSubprocess carries this process's ini settings (a
    // `php -d memory_limit=…` included) to the child. The entry script goes
    // by absolute path: `dr` changes directory to the Drupal root before
    // running a command, so a relative argv[0] no longer resolves.
    $arguments = [get_included_files()[0], $command];
    $url = (new ArgvInput())->getParameterOption('--url', NULL);
    if (is_string($url) && $url !== '') {
      $arguments[] = '--url=' . $url;
    }
    foreach ($options as $name => $value) {
      if ($value === TRUE) {
        $arguments[] = '--' . $name;
      }
      elseif ($value !== FALSE && $value !== NULL) {
        $arguments[] = '--' . $name . '=' . $value;
      }
    }
    return new PhpSubprocess($arguments);
  }

  /**
   * Block until a started process exits, poking $keepAlive every 30 seconds.
   */
  protected function wait(Process $process, ?callable $keepAlive): int {
    $last = time();
    while ($process->isRunning()) {
      usleep(200_000);
      if ($keepAlive && time() - $last >= 30) {
        $keepAlive();
        $last = time();
      }
    }
    // A child that died without an exit status is a failure, not a success.
    return $process->getExitCode() ?? 1;
  }

  /**
   * Create a directory the build needs, or refuse with a message naming it.
   *
   * @throws \RuntimeException
   */
  protected function ensureDir(string $dir, string $role): void {
    if (!is_dir($dir) && !$this->fileSystem->mkdir($dir, 0755, TRUE)) {
      throw new \RuntimeException(sprintf('Failed to create %s directory: %s', $role, $dir));
    }
  }

}
