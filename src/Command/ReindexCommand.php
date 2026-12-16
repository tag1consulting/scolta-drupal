<?php

declare(strict_types=1);

namespace Drupal\scolta\Command;

use Drupal\scolta\Service\ScoltaContentGatherer;
use Drupal\scolta\Service\ScoltaReindexer;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Queues entities for reindexing without re-saving them.
 *
 * For when the indexed output is stale but the content is not: an alter hook
 * changed, a field mapping was added, a text format was rewritten. Saving
 * every node would work but rewrites `changed` on content nobody edited; a
 * scoped scolta:build cannot do it at all, because a build publishes a whole
 * new index and is refused when the existing one holds pages outside the
 * scope.
 *
 * The queueing itself lives in the scolta.reindexer service, so code that
 * re-extracts derived text can queue a reindex without a command.
 *
 * @internal
 */
#[AsCommand(
  name: self::NAME,
  description: 'Queue entities for reindexing without re-saving them.',
  aliases: ['sri'],
  usages: [
    self::NAME . ' node article',
    self::NAME . ' node --ids=12,34',
  ],
)]
class ReindexCommand {

  public const string NAME = 'scolta:reindex';

  public function __construct(
    protected readonly ScoltaContentGatherer $contentGatherer,
    protected readonly ScoltaReindexer $reindexer,
  ) {}

  /**
   * Queues the entities.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Argument('Entity type ID, e.g. node.')]
    string $entityType,
    #[Argument('Bundle to reindex. Omit for every configured bundle of the type.')]
    string $bundle = '',
    #[Option('Comma-separated entity IDs to reindex instead of a whole bundle.')]
    string $ids = '',
  ): int {
    $io = new SymfonyStyle($input, $output);
    $configured = $this->contentGatherer->entityTypes();
    if (!array_key_exists($entityType, $configured)) {
      throw new \RuntimeException(sprintf(
        'Entity type %s is not indexed by Scolta. Configured types: %s.',
        $entityType,
        implode(', ', array_keys($configured)),
      ));
    }
    if ($bundle !== '' && $configured[$entityType] !== [] && !in_array($bundle, $configured[$entityType], TRUE)) {
      throw new \RuntimeException(sprintf(
        'Bundle %s of %s is not indexed by Scolta. Configured bundles: %s.',
        $bundle,
        $entityType,
        implode(', ', $configured[$entityType]),
      ));
    }

    $idList = array_filter(array_map('trim', explode(',', $ids)), 'strlen');
    if ($idList === []) {
      $idList = $this->contentGatherer->publishedIdsInBundle($entityType, $bundle);
    }

    $result = $this->reindexer->queue($entityType, $idList);
    if ($result['skipped'] > 0) {
      $io->warning(sprintf('%d of the given IDs are unpublished, missing, or in a bundle Scolta does not index; they were skipped.', $result['skipped']));
    }
    if ($result['entities'] === 0) {
      $io->warning('Nothing to reindex.');
      return Command::SUCCESS;
    }

    $io->success(sprintf(
      'Queued %d %s entities (%d pages) for reindexing. The next queue:run scolta_rebuild tick applies them.',
      $result['entities'],
      $entityType,
      $result['pages'],
    ));
    return Command::SUCCESS;
  }

}
