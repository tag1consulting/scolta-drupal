<?php

declare(strict_types=1);

namespace Drupal\scolta\Command;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\scolta\Console\OutputFormat;
use Drupal\scolta\Plugin\QueueWorker\ScoltaRebuildWorker;
use Drupal\scolta\Service\IndexBuildRunner;
use Drupal\scolta\Service\IndexLocator;
use Drupal\scolta\Service\ScoltaAiService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Tag1\Scolta\Index\BuildState;

/**
 * Shows Scolta status: build directory, index, AI provider, cache.
 *
 * Prints structured data on stdout, YAML by default so the section groupings
 * survive machine consumption, or JSON with --format=json.
 *
 * @internal
 */
#[AsCommand(
  name: self::NAME,
  description: 'Show Scolta status: build directory, index, AI provider, cache.',
  aliases: ['sst'],
  usages: [self::NAME . ' --format=json'],
)]
class StatusCommand {

  public const string NAME = 'scolta:status';

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly QueueFactory $queueFactory,
    protected readonly IndexBuildRunner $runner,
    protected readonly IndexLocator $indexLocator,
    protected readonly ScoltaAiService $aiService,
  ) {}

  /**
   * Prints the status report.
   */
  public function __invoke(
    OutputInterface $output,
    #[Option('The output format: yaml or json.')]
    OutputFormat $format = OutputFormat::Yaml,
  ): int {
    $output->writeln($format->encode($this->report()));
    return Command::SUCCESS;
  }

  /**
   * Builds the status report.
   *
   * @return array<string, array<string, mixed>>
   *   Sections keyed build_directory, build, pagefind_index and ai_provider.
   */
  protected function report(): array {
    $config = $this->configFactory->get('scolta.settings');
    $status = [];

    // Build directory.
    $buildDirConfig = $config->get('pagefind.build_dir') ?? 'public://scolta-build';
    $resolvedBuildDir = $this->runner->buildDir();
    $status['build_directory'] = [
      'configured' => $buildDirConfig,
      'resolved' => $resolvedBuildDir,
      'exists' => is_dir($resolvedBuildDir),
    ];

    // Anything in flight: a queued rebuild, and the manifest a running or
    // half-finished build leaves in the state directory. All of it is a few
    // small file reads plus one queue count, so status can afford it.
    $status['build'] = [
      'queued_items' => (int) $this->queueFactory->get(ScoltaRebuildWorker::QUEUE_NAME)->numberOfItems(),
      // What the build is doing: idle, gathering, merging, publishing, or
      // interrupted when the manifest says 'building' but no live process
      // holds the lock (a segment that died, waiting for a resume).
      'activity' => 'idle',
    ];
    if (is_dir($resolvedBuildDir)) {
      $buildState = new BuildState($resolvedBuildDir);
      if ($buildState->shouldResume() !== NULL) {
        $phase = $buildState->phase() ?? BuildState::PHASE_GATHERING;
        $status['build']['activity'] = $buildState->isRunning() ? $phase : 'interrupted';
        $status['build'] += [
          'started' => $buildState->getStartTime(),
          'segment' => $buildState->segment(),
          'pages_processed' => $buildState->getPagesProcessed(),
        ];
        // Chunks committed over the chunk count the pre-gather entity total
        // implies. Documents that produce no page make that total an
        // over-estimate, so it describes only the gather and is left out once
        // the build has moved on to merging.
        if ($phase === BuildState::PHASE_GATHERING) {
          $status['build']['progress'] = round($buildState->getProgress() * 100, 1) . '%';
        }
        $lock = $buildState->lockDiagnostics();
        if ($lock !== NULL) {
          $status['build']['lock'] = [
            'pid' => $lock['pid'],
            'host' => $lock['host'],
            // A live build rewrites its lock record every
            // BuildState::HEARTBEAT_INTERVAL_SECONDS; once the last one is
            // STALE_LOCK_SECONDS old the holder is presumed dead.
            'heartbeat_age_seconds' => $lock['age_seconds'],
            'stale_after_seconds' => BuildState::STALE_LOCK_SECONDS,
            'stale' => $lock['stale'],
          ];
        }
        // Why the last run that reported stopped. 'memory_abort' means it
        // yielded on purpose and wants another segment; any other error means
        // the chain stopped and nothing will resume the build on its own. A
        // segment killed outright (OOM killer) records nothing, so this can
        // describe an earlier segment — hence recorded_at, to compare against
        // the build's own start time.
        $outcome = $buildState->readOutcome();
        if ($outcome !== NULL) {
          $status['build']['last_segment'] = [
            'success' => $outcome['success'],
            'error' => $outcome['error'],
            'pages_processed' => $outcome['pages_processed'],
            'recorded_at' => $outcome['recorded_at'],
          ];
        }
      }
    }

    // Pagefind index.
    $outputDir = $config->get('pagefind.output_dir') ?? 'public://scolta-pagefind';
    $resolvedDir = $this->runner->resolvePath($outputDir);
    $location = $this->indexLocator->locate($resolvedDir);
    $status['pagefind_index'] = ['path' => $outputDir];
    if ($location !== NULL) {
      // Read the count from pagefind-entry.json rather than counting fragment
      // files: on NFS with a six-figure corpus that glob() is minutes-slow
      // (see PagefindBuilder::getStatus()), and status only needs a number.
      $pageCount = $this->indexLocator->pageCount($location);
      if ($pageCount === NULL) {
        $pageCount = $this->indexLocator->countFragments($location);
      }
      $mtime = filemtime($location['indexFile']);
      $status['pagefind_index']['built'] = TRUE;
      $status['pagefind_index']['pages'] = $pageCount;
      $status['pagefind_index']['last_built'] = $mtime ? date('Y-m-d H:i:s', $mtime) : NULL;
    }
    else {
      $status['pagefind_index']['built'] = FALSE;
    }

    // AI provider. Routing only goes through the Drupal AI module when the
    // admin explicitly selected 'drupal_ai' AND the module is installed —
    // mirror that here instead of reporting on module presence alone.
    //
    // No coalescing to a provider nobody chose: an empty value means AI is
    // off, and a status command has to report that rather than name Anthropic.
    $provider = $config->get('ai_provider') ?? '';
    if ($provider === '') {
      $providerRow = [
        'provider' => NULL,
        'note' => 'None selected — AI features are off (search is unaffected).',
      ];
    }
    elseif ($provider === 'drupal_ai' && $this->aiService->hasDrupalAiModule()) {
      $providerRow = ['provider' => 'drupal_ai', 'routing' => 'Drupal AI module'];
    }
    elseif ($provider === 'drupal_ai') {
      $providerRow = [
        'provider' => 'drupal_ai',
        'routing' => 'built-in client',
        'note' => 'drupal_ai selected but AI module not installed — falling back to built-in client.',
      ];
    }
    else {
      $providerRow = ['provider' => $provider, 'routing' => 'built-in client'];
    }
    // The source and the description come from the same resolution the client
    // uses, so `status` cannot claim Amazee.ai while an explicit key serves
    // every request (scolta-php#252).
    $resolvedKey = $this->aiService->resolveApiKey();
    $providerRow['api_key'] = [
      'source' => $resolvedKey->source->value,
      'description' => $resolvedKey->describe(),
    ];

    // The same cache marker /health reads via HealthChecker, so a provider
    // whose stored credentials are being rejected is reported here too rather
    // than only surfacing once someone happens to check /health. A cached
    // marker, not a live probe — see KeyExpiryRecovery and
    // docs/HEALTH_REFERENCE.md in scolta-php.
    $authFailure = $this->aiService->getAmazeeAuthFailure();
    $providerRow['auth_failing'] = $authFailure['failing'];
    $providerRow['auth_failing_since'] = $authFailure['failing'] && $authFailure['since'] !== NULL
      ? date('c', $authFailure['since'])
      : NULL;

    $status['ai_provider'] = $providerRow;

    return $status;
  }

}
