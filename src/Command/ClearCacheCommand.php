<?php

declare(strict_types=1);

namespace Drupal\scolta\Command;

use Drupal\Core\Cache\CacheBackendInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Clears Scolta caches (expansion and summary).
 *
 * Empties the cache.scolta bin, which holds only cached AI responses. The
 * Amazee auth-failure marker lives in cache.default and is left alone. A
 * scolta.settings or system.site save already retires the AI entries through
 * their cache tags, and index builds do not touch them at all (see
 * AiApiControllerBase::CACHE_TAGS), so this is for everything else: a new
 * scolta-php whose default prompts changed, or a site-specific prompt enricher
 * whose output changed.
 *
 * @internal
 */
#[AsCommand(
  name: self::NAME,
  description: 'Clear Scolta caches (expansion and summary).',
  aliases: ['scc'],
)]
class ClearCacheCommand {

  public const string NAME = 'scolta:clear-cache';

  public function __construct(
    #[Autowire(service: 'cache.scolta')]
    protected readonly CacheBackendInterface $cache,
  ) {}

  /**
   * Clears the cache.scolta bin.
   */
  public function __invoke(InputInterface $input, OutputInterface $output): int {
    $this->cache->deleteAll();
    (new SymfonyStyle($input, $output))->success('Scolta caches cleared.');
    return Command::SUCCESS;
  }

}
