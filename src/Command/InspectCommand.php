<?php

declare(strict_types=1);

namespace Drupal\scolta\Command;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\ParamConverter\ParamNotConvertedException;
use Drupal\scolta\Console\OutputFormat;
use Drupal\scolta\Service\IndexBuildRunner;
use Drupal\scolta\Service\IndexLocator;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Tag1\Scolta\Index\CborDecoder;
use Tag1\Scolta\Index\PageTableLedger;
use Tag1\Scolta\Storage\FilesystemDriver;

/**
 * Shows what the index holds for an entity, by URL or by type and ID.
 *
 * A fragment file is named by a content hash, so nothing on disk maps a URL to
 * one. The join is made through two tables the build already keeps: the
 * page-table ledger in the state directory (item ID → ordinal) and the pf_meta
 * page table (ordinal → fragment hash). Three file reads, whatever the corpus
 * size; an earlier draft gunzipped every fragment in the index.
 *
 * @internal
 */
#[AsCommand(
  name: self::NAME,
  description: 'Show what the index holds for an entity, by URL or by type and ID.',
  aliases: ['sin'],
  usages: [
    self::NAME . ' /node/123',
    self::NAME . ' --entity-type=node --entity-id=123',
    self::NAME . ' /node/123 --format=json',
  ],
)]
class InspectCommand {

  public const string NAME = 'scolta:inspect';

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly IndexBuildRunner $runner,
    protected readonly IndexLocator $indexLocator,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'router.no_access_checks')]
    protected readonly UrlMatcherInterface $router,
  ) {}

  /**
   * Prints the indexed fragment of the entity and of each translation.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Argument('Path of the entity, e.g. /node/123 or an alias; the leading slash is optional. Omit to use --entity-type and --entity-id.')]
    string $url = '',
    #[Option('Entity type ID, e.g. node. Requires --entity-id.')]
    string $entityType = '',
    #[Option('Entity ID. Requires --entity-type.')]
    string $entityId = '',
    #[Option('The output format: yaml or json.')]
    OutputFormat $format = OutputFormat::Yaml,
  ): int {
    $io = new SymfonyStyle($input, $output);
    $config = $this->configFactory->get('scolta.settings');
    $outputDir = $config->get('pagefind.output_dir') ?? 'public://scolta-pagefind';
    $location = $this->indexLocator->locate($this->runner->resolvePath($outputDir));
    if ($location === NULL) {
      throw new \RuntimeException(sprintf('No built index under %s. Run scolta:build first.', $outputDir));
    }

    $entity = $url !== ''
      ? $this->entityFromUrl($url)
      : $this->entityFromId($entityType, $entityId);

    $ledger = new PageTableLedger($this->runner->buildDir(), new FilesystemDriver());
    if ($ledger->isEmpty()) {
      throw new \RuntimeException('No page-table ledger in the build directory. Run scolta:build first.');
    }
    $metaFiles = glob(dirname($location['indexFile']) . '/pagefind.*.pf_meta') ?: [];
    if ($metaFiles === []) {
      throw new \RuntimeException('No pf_meta in the index. Run scolta:build first.');
    }
    $pageTable = CborDecoder::decodeArtifact($metaFiles[0])[1];

    // Item IDs are 'node:42' for the source language and 'node:42-es' for a
    // translation (ScoltaContentGatherer::itemId()).
    $key = $entity->getEntityTypeId() . ':' . $entity->id();
    $matches = [];
    foreach ($ledger->rowsByOrdinal() as $ordinal => $row) {
      if ($row['id'] !== $key && !str_starts_with($row['id'], $key . '-')) {
        continue;
      }
      $hash = (string) ($pageTable[$ordinal][0] ?? '');
      $fragment = $hash === '' ? NULL : $this->readFragment($location['fragmentDir'] . '/' . $hash . '.pf_fragment');
      if ($fragment === NULL) {
        // The ledger says the page is indexed but the index disagrees: the
        // two are out of step, which a plain "not indexed" would hide.
        $io->getErrorStyle()->warning(sprintf(
          '%s is at ordinal %d in the page-table ledger but its fragment (%s) is missing or unreadable. Run scolta:build.',
          $row['id'],
          $ordinal,
          $hash === '' ? 'no hash in pf_meta' : $hash,
        ));
        continue;
      }
      $matches[$row['id']] = $fragment;
    }

    if ($matches === []) {
      $io->getErrorStyle()->warning(sprintf('Nothing in the index is indexed for %s. It may not be indexed, or the index may predate it.', $key));
    }
    $output->writeln($format->encode($matches));
    return Command::SUCCESS;
  }

  /**
   * The entity a path routes to: the upcast entity among its route parameters.
   */
  private function entityFromUrl(string $path): EntityInterface {
    try {
      $parameters = $this->router->match('/' . ltrim($path, '/'));
    }
    catch (ResourceNotFoundException | MethodNotAllowedException | ParamNotConvertedException) {
      throw new \RuntimeException(sprintf('%s does not route to anything.', $path));
    }
    foreach ($parameters as $parameter) {
      if ($parameter instanceof EntityInterface) {
        return $parameter;
      }
    }
    throw new \RuntimeException(sprintf('%s does not route to an entity.', $path));
  }

  /**
   * The entity of a type with an ID.
   */
  private function entityFromId(string $entityType, string $entityId): EntityInterface {
    if ($entityType === '' || $entityId === '') {
      throw new \RuntimeException('Pass a URL, or both --entity-type and --entity-id.');
    }
    if (!$this->entityTypeManager->hasDefinition($entityType)) {
      throw new \RuntimeException(sprintf('No such entity type: %s.', $entityType));
    }
    $entity = $this->entityTypeManager->getStorage($entityType)->load($entityId);
    if ($entity === NULL) {
      throw new \RuntimeException(sprintf('No %s with ID %s.', $entityType, $entityId));
    }
    return $entity;
  }

  /**
   * Decodes one fragment file: gzipped "pagefind_dcd" + JSON.
   *
   * @return array|null
   *   The decoded fragment, or NULL when the file is missing or is not one.
   */
  private function readFragment(string $file): ?array {
    $raw = @gzdecode((string) @file_get_contents($file));
    if ($raw === FALSE || !str_starts_with($raw, 'pagefind_dcd')) {
      return NULL;
    }
    $decoded = json_decode(substr($raw, strlen('pagefind_dcd')), TRUE);
    return is_array($decoded) ? $decoded : NULL;
  }

}
