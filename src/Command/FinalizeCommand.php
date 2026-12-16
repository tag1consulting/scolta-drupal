<?php

declare(strict_types=1);

namespace Drupal\scolta\Command;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\scolta\Service\IndexBuildRunner;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Tag1\Scolta\Index\IndexBuildOrchestrator;

/**
 * Merges committed index chunks into the final Pagefind-compatible index.
 *
 * Use this after scolta:build exits with "merge deferred" on large corpora
 * where the PHP heap is too fragmented to merge in-process. The chunks must
 * already be committed to the build state directory.
 *
 * @internal
 */
#[AsCommand(
  name: self::NAME,
  description: 'Merge committed index chunks into the final Pagefind-compatible index.',
  aliases: ['sf'],
)]
class FinalizeCommand {

  public const string NAME = 'scolta:finalize';

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly IndexBuildRunner $runner,
    protected readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    #[Autowire(service: 'logger.channel.scolta')]
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * Runs the merge.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Option('Build state directory.')]
    string $stateDir = '',
    #[Option('Output directory for the final index.')]
    string $outputDir = '',
    #[Option('Memory profile or byte value.')]
    ?string $memoryBudget = NULL,
  ): int {
    $io = new SymfonyStyle($input, $output);
    $config = $this->configFactory->get('scolta.settings');

    $resolvedOutputDir = $outputDir ?: $this->runner->resolvePath(
      $config->get('pagefind.output_dir') ?? 'public://scolta-pagefind'
    );
    $resolvedStateDir = $stateDir ?: $this->runner->buildDir($this->logger);

    $budget = $this->runner->memoryBudget($memoryBudget);

    $this->logger->notice('Finalizing index: merging chunks from {state} into {out}', [
      'state' => $resolvedStateDir,
      'out' => $resolvedOutputDir,
    ]);

    $language = $config->get('ai_languages')[0] ?? 'en';
    $orchestrator = new IndexBuildOrchestrator($resolvedStateDir, $resolvedOutputDir, NULL, $language);
    $report = $orchestrator->finalize($budget, $this->logger);

    if (!$report->success) {
      $io->error(sprintf('Finalize failed: %s', $report->error ?? 'unknown'));
      return Command::FAILURE;
    }

    $io->success(sprintf(
      'Index finalized: %d pages in %ss (%s peak RAM).',
      $report->pagesProcessed,
      $report->durationSeconds,
      $report->peakMemoryMb(),
    ));
    $this->cacheTagsInvalidator->invalidateTags(['scolta_search_index']);
    return Command::SUCCESS;
  }

}
