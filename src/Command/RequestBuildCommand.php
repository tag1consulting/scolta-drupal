<?php

declare(strict_types=1);

namespace Drupal\scolta\Command;

use Drupal\Core\Queue\QueueFactory;
use Drupal\scolta\Plugin\QueueWorker\ScoltaRebuildWorker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Queues one full index rebuild for the next scolta_rebuild queue run.
 *
 * For operators and deploy scripts. One waiting request is enough — the
 * worker folds everything in the queue into one build — so a queue that
 * already holds an item gets nothing added.
 *
 * @internal
 */
#[AsCommand(
  name: self::NAME,
  description: 'Queue one full index rebuild for the next scolta_rebuild queue run.',
  aliases: ['srb'],
  usages: [self::NAME],
)]
class RequestBuildCommand {

  public const string NAME = 'scolta:request-build';

  public function __construct(
    protected readonly QueueFactory $queueFactory,
  ) {}

  /**
   * Queues the rebuild unless one is already waiting.
   */
  public function __invoke(InputInterface $input, OutputInterface $output): int {
    $io = new SymfonyStyle($input, $output);
    $queue = $this->queueFactory->get(ScoltaRebuildWorker::QUEUE_NAME);
    if ($queue->numberOfItems() > 0) {
      $io->note('A rebuild request is already waiting in the scolta_rebuild queue; nothing was added.');
      return Command::SUCCESS;
    }
    $queue->createItem(['type' => 'request-build']);
    $io->success('Queued a full index rebuild. The next queue:run scolta_rebuild tick runs it.');
    return Command::SUCCESS;
  }

}
