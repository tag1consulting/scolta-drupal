<?php

declare(strict_types=1);

namespace Drupal\scolta\Command;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\scolta\Progress\ConsoleProgressReporter;
use Drupal\scolta\Service\IndexBuildRunner;
use Drupal\scolta\Service\ScoltaAiService;
use Drupal\scolta\Service\ScoltaContentGatherer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Tag1\Scolta\Index\BuildIntentFactory;
use Tag1\Scolta\Index\IndexBuildOrchestrator;
use Tag1\Scolta\Index\MemoryBudget;
use Tag1\Scolta\Index\PageTableLedger;
use Tag1\Scolta\Index\ResumeChainRunner;
use Tag1\Scolta\Index\StatusReport;
use Tag1\Scolta\Prompt\DefaultPrompts;

/**
 * Builds the search index per the configured entity types.
 *
 * @internal
 */
#[AsCommand(
  name: self::NAME,
  description: 'Build the search index per the configured entity types.',
  aliases: ['sb'],
  help: <<<'HELP'
    Scoped builds: --bundle and --entity-ids are not for production. A build
    merges the pages it gathered into a whole new index and cannot carry over a
    page it never looked at, so a scoped build is a way to build an index
    holding only that scope, not a way to refresh part of a larger one. If the
    index already holds pages outside the scope, the build stops before
    publishing and the index that was already serving stays in place. To
    reflect an edit to a few nodes, save them and let cron apply the change
    incrementally; to refresh entities that did not change (an alter hook did),
    use scolta:reindex.
    HELP,
)]
class BuildCommand {

  public const string NAME = 'scolta:build';

  /**
   * Where the build's own progress lines and the runner's notices go.
   */
  protected SymfonyStyle $io;

  public function __construct(
    protected readonly IndexBuildRunner $runner,
    protected readonly ScoltaContentGatherer $contentGatherer,
    protected readonly ScoltaAiService $aiService,
    protected readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    #[Autowire(service: 'cache.scolta')]
    protected readonly CacheBackendInterface $cache,
    #[Autowire(service: 'logger.channel.scolta')]
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * Builds the index, then caches the resolved prompts.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Option('Entity type(s) to index, comma-separated.')]
    string $entityType = '',
    #[Option('Bundle to index. Scopes the build; see the help text.')]
    string $bundle = '',
    #[Option('Comma-separated entity IDs to index. Scopes the build; see the help text. Unloadable IDs are logged and skipped. --bundle is ignored.')]
    string $entityIds = '',
    #[Option('Skip fingerprint check and force a full rebuild.')]
    bool $force = FALSE,
    #[Option('Memory profile or byte value (e.g. conservative, 256M).')]
    ?string $memoryBudget = NULL,
    #[Option('Pages per chunk. Overrides the profile default and config setting.')]
    ?string $chunkSize = NULL,
    #[Option('Resume a previously interrupted build.')]
    bool $resume = FALSE,
    #[Option('Discard interrupted state and restart the build. Also discards the page-table ledger, renumbering every page from zero.')]
    bool $restart = FALSE,
    #[Option('Discard the page-table ledger under a plain build, renumbering every page from zero. Escape hatch for a corrupt page table (a duplicate page ordinal at the merge) without a full --restart. Cannot be combined with --resume.')]
    bool $resetLedger = FALSE,
  ): int {
    $this->io = new SymfonyStyle($input, $output);
    // The keys are the option names, which runResumeChain() repeats on every
    // segment it spawns.
    $options = [
      'entity-type' => $entityType,
      'bundle' => $bundle,
      'entity-ids' => $entityIds,
      'force' => $force,
      'memory-budget' => $memoryBudget,
      'chunk-size' => $chunkSize,
      'resume' => $resume,
      'restart' => $restart,
      'reset-ledger' => $resetLedger,
    ];
    if (!$this->build($options, $output)) {
      return Command::FAILURE;
    }

    $this->logger->notice('Caching resolved prompts...');
    $this->cacheResolvedPrompts();
    return Command::SUCCESS;
  }

  /**
   * Builds the index in PHP.
   *
   * @param array<string, mixed> $options
   *   The command options, keyed by option name.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   Where the progress bar goes.
   *
   * @return bool
   *   FALSE when the build could not start; failures past that point throw.
   */
  private function build(array $options, OutputInterface $output): bool {
    $entityTypes = $this->runner->entityTypes($options['entity-type']);
    $bundle = $options['bundle'];

    $budget = $this->runner->memoryBudget($options['memory-budget'], $options['chunk-size']);

    try {
      $resolvedOutputDir = $this->runner->outputDir();
      $resolvedStateDir = $this->runner->stateDir($this->logger);
    }
    catch (\RuntimeException $e) {
      $this->io->error($e->getMessage());
      return FALSE;
    }

    // A bundle or an ID list belongs to one entity type, so scoping a
    // multi-type build is ambiguous rather than merely unusual.
    if (count($entityTypes) > 1 && ($bundle !== '' || $options['entity-ids'] !== '')) {
      throw new \RuntimeException('--bundle and --entity-ids scope one entity type; pass --entity-type=<type> with them.');
    }

    // NULL means "no scoping" — the build walks the whole corpus. An explicit
    // ID list, even one that resolved to nothing, must not fall through to a
    // full walk.
    $entityIds = $options['entity-ids'] !== ''
      ? $this->resolveEntityIds($entityTypes[0], $options['entity-ids'])
      : NULL;

    $totalCount = $entityIds !== NULL
      ? count($entityIds)
      : array_sum(array_map(fn(string $type) => $this->contentGatherer->gatherCount($type, $bundle), $entityTypes));
    if ($totalCount === 0) {
      $this->io->warning('No content found to index.');
      return TRUE;
    }
    $this->logger->notice('Gathering content: {count} entities.', ['count' => $totalCount]);

    $resume = $options['resume'];

    // Anything that narrows the gather makes this a partial build, and the
    // orchestrator has to be told: several of its stages read "this build
    // never yielded that page" as "that page was deleted at the source". On
    // production a `--bundle=tntl` build gathered 1,518 pages and released the
    // other ~14,600 ledger rows on exactly that inference, publishing an index
    // of 16,166 fragments with 1,518 live pages. See
    // BuildIntent::withPartialScope().
    //
    // --resume is not passed through: a resumed segment inherits the scope the
    // manifest recorded when the build was started.
    $scoped = $entityIds !== NULL || $bundle !== '';

    try {
      $intent = BuildIntentFactory::fromFlags(
        $resume,
        $options['restart'],
        $totalCount,
        $budget,
        partial: $scoped,
        resetLedger: $options['reset-ledger'],
      );
    }
    catch (\LogicException $e) {
      // The library's message explains the refusal (--reset-ledger with
      // --resume, or with a partial scope) and what to run instead.
      throw new \RuntimeException($e->getMessage(), 0, $e);
    }

    $reporter = new ConsoleProgressReporter($output);
    $orchestrator = $this->orchestrator($resolvedStateDir, $resolvedOutputDir, $this->runner->language());

    $resumeCursors = $resume ? $this->runner->resumeCursors($orchestrator) : [];
    foreach ($resumeCursors as $type => $id) {
      $this->logger->notice('Resuming the {type} walk at entity {id}.', ['type' => $type, 'id' => $id]);
    }

    // The timestamp manifest goes to the gatherer under --force too: --force
    // is a rule about what this build READS (reload every entity, trust
    // nothing cached), and withholding the manifest also stopped the build
    // WRITING to it, so a --force build emptied the very state that makes the
    // next build incremental.
    $report = $this->runner->runSegment($orchestrator, $intent, $entityTypes, $resumeCursors, $this->logger, $reporter, $bundle, $entityIds, $options['force']);

    if ($report->success) {
      $this->reportBuildSuccess($report, $resolvedOutputDir);
      return TRUE;
    }

    // A refusal is not a failure of the indexer; it is the guard working. The
    // published index is untouched, so say what happened and what to do rather
    // than reporting a broken build.
    //
    // Deliberately does not offer --force: that governs what a build READS
    // (reload every entity, trust nothing cached) and not what it gathers, so
    // a scoped --force build gathers the same subset and is refused the same
    // way. Suggesting it would send an operator round the loop again.
    if (str_starts_with((string) $report->error, 'scoped build refused')) {
      throw new \RuntimeException(sprintf(
        "This build was scoped%s, and %s\n\n"
        . "To refresh the whole index, re-run with no scoping options:\n"
        . "  scolta:build\n\n"
        . "To reflect an edit to a few entities, no command is needed — saving an\n"
        . "entity queues it and cron applies the change to the published index. To\n"
        . "refresh entities that did not change (the alter logic did), run\n"
        . "scolta:reindex.\n\n"
        . "To narrow the index to this scope for good, the page-table ledger has to\n"
        . "go first, because it is what still holds the out-of-scope pages. Neither\n"
        . "--restart nor --reset-ledger will do it: both refuse a scoped build, since\n"
        . "an empty ledger is what lets a scoped build delete the rest of the site.\n"
        . "Delete %s and %s and re-run the scoped build; it will renumber every page,\n"
        . 'so every fragment URL changes and visitors refetch the index.',
        $entityIds !== NULL ? ' with --entity-ids' : ' with --bundle=' . $bundle,
        $report->error,
        $resolvedStateDir . '/' . PageTableLedger::FILENAME,
        $resolvedStateDir . '/' . PageTableLedger::JOURNAL_FILENAME,
      ));
    }

    if ($report->error === 'index_only_complete') {
      // PHP heap fragmented after indexing — merge must run in a fresh process.
      $this->logger->notice('All {pages} pages indexed ({chunks} chunks on disk). Running finalize in a fresh process...', [
        'pages' => $report->pagesProcessed,
        'chunks' => $report->chunksWritten,
      ]);
      $this->spawnFinalize($resolvedStateDir, $resolvedOutputDir, $budget->totalBudgetBytes());
      // spawnFinalize() throws unless the child exited 0, so reaching here
      // means an index was published. Verify it before saying so.
      $this->confirmChainComplete($resolvedOutputDir, FALSE);
      return TRUE;
    }

    if ($report->error === 'memory_abort') {
      if ($report->chunksWritten === 0) {
        throw new \RuntimeException(sprintf(
          'Memory limit hit before any chunk was committed, so nothing was indexed. '
          . 'Raise PHP memory_limit (currently %s) or lower --chunk-size, then re-run.',
          ini_get('memory_limit') ?: 'unknown',
        ));
      }

      // A segment spawned by runResumeChain() reports its own outcome and lets
      // the process driving the chain decide what happens next. Nesting a
      // chain inside every segment would keep one bootstrapped Drupal alive
      // per segment. An operator's own `--resume` is not a segment: it owns
      // the build like a fresh one does, and chains. It used to throw here,
      // so a 124k-entity site whose first build had been interrupted got one
      // segment per hand-launched command, each ending with this message.
      if (ResumeChainRunner::isSegment()) {
        throw new \RuntimeException(sprintf(
          'Memory limit reached after %d pages. The build is incomplete and the index has not been '
          . 'republished. Re-run `scolta:build --resume` to continue, or raise memory_limit.',
          $report->pagesProcessed,
        ));
      }

      $this->runResumeChain($options, $budget, $report, $orchestrator, $resolvedOutputDir);
      return TRUE;
    }

    throw new \RuntimeException('Indexer failed: ' . ($report->error ?? 'unknown'));
  }

  /**
   * Resolves an --entity-ids value to the IDs the build can actually index.
   *
   * Keeps the subset of the requested IDs that names a published entity, in
   * ascending ID order — the same publishability rule gather() applies to the
   * whole corpus. Everything else — a malformed token, an ID that does not
   * exist, an unpublished entity — is reported in one notice rather than
   * silently producing a smaller index than the operator asked for.
   *
   * @param string $entityType
   *   The entity type the IDs belong to.
   * @param string $raw
   *   The comma-delimited option value.
   *
   * @return string[]
   *   The published entity IDs, possibly empty.
   */
  private function resolveEntityIds(string $entityType, string $raw): array {
    $requested = array_values(array_unique(array_filter(
      array_map('trim', explode(',', $raw)),
      static fn(string $id): bool => $id !== '',
    )));

    $numeric = array_filter($requested, 'ctype_digit');
    $published = array_map('strval', $this->contentGatherer->publishedIds($entityType, array_values($numeric)));

    $skipped = array_diff($requested, $published);
    if (!empty($skipped)) {
      $this->logger->notice('Entity IDs that could not be loaded (missing or unpublished): {ids}.', [
        'ids' => implode(', ', $skipped),
      ]);
    }

    return $published;
  }

  /**
   * Drives resume segments to completion, in the foreground.
   *
   * This used to be `exec('drush … --resume &')`: the command returned in
   * seconds having indexed nothing, exited 0, and left a detached chain of
   * about twenty processes to decide the real outcome with nobody reading the
   * result. The process that was asked to build the index now owns whether
   * it exists. The loop is scolta-php's ResumeChainRunner, via the shared
   * IndexBuildRunner; this supplies the options every segment must repeat.
   *
   * @param array<string, mixed> $options
   *   The original command options.
   * @param \Tag1\Scolta\Index\MemoryBudget $budget
   *   Memory budget to pass to each segment.
   * @param \Tag1\Scolta\Index\StatusReport $firstReport
   *   The report from the segment that ran in this process.
   * @param \Tag1\Scolta\Index\IndexBuildOrchestrator $orchestrator
   *   The orchestrator that ran it.
   * @param string $outputDir
   *   Resolved index output directory.
   *
   * @throws \RuntimeException
   *   When the chain stalls, exceeds its segment budget, or fails.
   */
  private function runResumeChain(array $options, MemoryBudget $budget, StatusReport $firstReport, IndexBuildOrchestrator $orchestrator, string $outputDir): void {
    $repeat = [];
    foreach (['entity-type', 'bundle', 'entity-ids', 'chunk-size'] as $name) {
      if (isset($options[$name]) && $options[$name] !== '') {
        $repeat[$name] = (string) $options[$name];
      }
    }
    // --force must survive segmentation: an unforced segment serves any
    // entity whose changed timestamp matches the manifest from cached
    // references, and the manifest still holds the previous build's entries
    // for the whole corpus because pruneAndSave() only runs at end-of-build,
    // which the aborting parent never reached. Without this, a forced build
    // big enough to segment silently degrades to incremental for its tail.
    if (!empty($options['force'])) {
      $repeat['force'] = TRUE;
    }

    $report = $this->runner->resumeChain($orchestrator->coordinator()->buildState(), $firstReport, $budget, $this->logger, $this->runSegmentProcess(...), $repeat);
    if (!$report->success) {
      throw new \RuntimeException($report->error ?? 'The resume chain failed.');
    }
    $this->confirmChainComplete($outputDir, TRUE);
  }

  /**
   * The orchestrator a build runs through.
   *
   * A seam: a kernel test overrides it to inject a memory-pressure probe, the
   * only way to reach the yield path without a corpus that fills the heap.
   */
  protected function orchestrator(string $stateDir, string $outputDir, string $language): IndexBuildOrchestrator {
    return new IndexBuildOrchestrator($stateDir, $outputDir, NULL, $language);
  }

  /**
   * Runs a child scolta:build segment in the foreground; returns its exit code.
   *
   * Protected so a kernel test can observe the segment instead of running a
   * child that would run against the wrong database.
   *
   * @param array<string, mixed> $options
   *   The segment's command options.
   * @param array<string, string> $env
   *   Environment variables to set for the child.
   */
  protected function runSegmentProcess(array $options, array $env): int {
    return $this->runner->runCommand(self::NAME, $options, $env);
  }

  /**
   * Confirms an index built across several processes, counting what is on disk.
   *
   * The page count belongs to whichever process finished the work, and this
   * one only ran a segment of it, so it reports the fragments actually
   * published rather than repeating its own partial figure as if it were the
   * total.
   *
   * @throws \RuntimeException
   *   When no complete index was published.
   */
  private function confirmChainComplete(string $outputDir, bool $chained): void {
    IndexBuildOrchestrator::verifyIndexComplete($outputDir);

    $fragments = glob($outputDir . '/pagefind/fragment/*.pf_fragment') ?: [];
    $this->io->success(sprintf(
      'Index built: %d pages on disk%s.',
      count($fragments),
      $chained ? ' (completed across resume segments)' : ' (finalized in a fresh process)',
    ));
    $this->cacheTagsInvalidator->invalidateTags(['scolta_search_index']);
  }

  /**
   * Announces a completed build and invalidates the search caches.
   *
   * @throws \RuntimeException
   *   When no complete index was published.
   */
  private function reportBuildSuccess(StatusReport $report, string $outputDir): void {
    IndexBuildOrchestrator::verifyIndexComplete($outputDir);

    $this->io->success(sprintf(
      'Index built: %d pages in %ss (%s peak RAM).',
      $report->pagesProcessed,
      $report->durationSeconds,
      $report->peakMemoryMb(),
    ));
    $this->cacheTagsInvalidator->invalidateTags(['scolta_search_index']);
  }

  /**
   * Runs scolta:finalize in a fresh PHP process.
   *
   * After large-corpus indexing the heap is too fragmented to run the merge
   * in-process. This spawns a child command so the merge starts with a clean
   * heap.
   */
  private function spawnFinalize(string $stateDir, string $outputDir, int $budgetBytes): void {
    $this->logger->notice('Running scolta:finalize in a fresh process.');
    $exitCode = $this->runner->runCommand(FinalizeCommand::NAME, [
      'state-dir' => $stateDir,
      'output-dir' => $outputDir,
      'memory-budget' => round($budgetBytes / 1_048_576) . 'M',
    ], []);

    if ($exitCode !== 0) {
      throw new \RuntimeException(sprintf(
        'scolta:finalize exited with code %d, so the merge did not complete and no index was published. '
        . 'Re-run scolta:finalize once memory pressure has eased.',
        $exitCode,
      ));
    }
  }

  /**
   * Pre-resolves and caches all prompt templates.
   *
   * Stores resolved prompts in Drupal's cache so API endpoints can read them
   * without resolving on every request.
   */
  private function cacheResolvedPrompts(): void {
    $config = $this->aiService->getConfig();
    $siteName = $config->siteName;
    $siteDescription = $config->siteDescription;

    $prompts = [
      'expand_query' => DefaultPrompts::resolve(DefaultPrompts::EXPAND_QUERY, $siteName, $siteDescription),
      'summarize' => DefaultPrompts::resolve(DefaultPrompts::SUMMARIZE, $siteName, $siteDescription),
      'follow_up' => DefaultPrompts::resolve(DefaultPrompts::FOLLOW_UP, $siteName, $siteDescription),
    ];

    $cacheTtl = $config->cacheTtl > 0 ? $config->cacheTtl : 2592000;
    foreach ($prompts as $name => $resolved) {
      $this->cache->set("scolta.prompt.{$name}", $resolved, time() + $cacheTtl);
    }

    $this->io->success('Cached resolved prompts for: ' . implode(', ', array_keys($prompts)));
  }

}
