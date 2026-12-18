<?php

declare(strict_types=1);

namespace Drupal\scolta\Service;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Theme\ThemeInitializationInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Psr\Log\LoggerInterface;
use Tag1\Scolta\Export\ContentItem;
use Tag1\Scolta\Index\CachedContentReference;
use Tag1\Scolta\Index\PhpIndexer;
use Tag1\Scolta\Index\TimestampManifest;

/**
 * Central content gathering service.
 *
 * Single source of truth for collecting indexable content across entity types.
 * The Drush build, the settings form's batch and the queue worker all
 * delegate to this class so the query logic lives in one place.
 *
 * Everything is gathered as the anonymous user: the ID queries are access
 * checked, so a node whose grant rows deny anonymous never reaches a page,
 * and every translation, field value and referenced label a loaded entity
 * contributes is checked for anonymous view access.
 *
 * When a TimestampManifest is passed in, an entity the access checked ID
 * query still returns whose latest changed timestamp and translation
 * languages match its manifest entry, and none of whose recorded translations
 * its own grant rows hide, is yielded as CachedContentReference objects
 * without being loaded or rendered, so a warm build costs a few queries per
 * ID page however large the corpus. Each manifest record carries the access
 * fingerprint it was rendered under (accessFingerprint(): the anonymous
 * role's permissions and admin flag), and a record from any other
 * fingerprint, or from a release that did not record one, is not reused, so a
 * permission change re-renders every entity as --force would. An access
 * change with no entity save, no grant row change and no permission change (a
 * module installed or uninstalled, an access hook's or field access's own
 * logic, a referenced or parent entity's access) reaches unchanged entities
 * only on a --force build.
 *
 * @since 1.0.0-rc1
 * @stability experimental
 */
class ScoltaContentGatherer {

  /**
   * Entities loaded per loadMultiple() call.
   *
   * 10 entities per load keeps the per-batch memory spike to ~2.5 MB. 100
   * caused 25+ MB spikes on large-article corpora (e.g. Wikipedia) that PHP's
   * allocator never returns, leading to monotonic heap growth. This is a
   * memory bound and is deliberately NOT the same number as ID_PAGE_SIZE.
   */
  private const LOAD_BATCH_SIZE = 10;

  /**
   * Entity IDs fetched per entity query.
   *
   * The cost of an entity query is per call, not per row: on a 124k-row corpus
   * asking for 1 ID measured 56.1 ms and asking for 500 measured 56.0 ms, and
   * the equivalent raw SELECT ran in 0.03 ms, so essentially all of it is
   * fixed overhead in the entity query layer rather than database work. Paging
   * IDs at the load batch size therefore paid that fixed cost 12,397 times for
   * a 124k-row walk. Fetching IDs in large pages and still loading entities
   * LOAD_BATCH_SIZE at a time separates the two concerns: query count drops by
   * this factor while the memory profile of a load is untouched.
   */
  private const ID_PAGE_SIZE = 200;

  /**
   * The access fingerprint reportAccessChange() last logged for.
   */
  private ?string $reportedFingerprint = NULL;

  /**
   * Entity types whose access a mapped reference checked in this batch.
   *
   * @var array<string, true>
   */
  private array $referencedTypes = [];

  /**
   * Constructs a ScoltaContentGatherer.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityRepositoryInterface $entityRepository
   *   Resolves referenced translations in the source language.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection (used for lightweight timestamp queries).
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler (used to invoke hook_scolta_content_item_alter).
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory (used to read field_mappings).
   * @param \Drupal\Core\Cache\MemoryCache\MemoryCacheInterface $entityMemoryCache
   *   The process-local entity cache (entity.memory_cache), emptied after each
   *   batch that loaded entities.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   Renders each translation in the configured view mode.
   * @param \Drupal\Core\Session\AccountSwitcherInterface $accountSwitcher
   *   Renders as the anonymous user, whoever runs the build.
   * @param \Drupal\Core\Theme\ThemeManagerInterface $themeManager
   *   Holds the active theme, switched to the default theme for each render.
   * @param \Drupal\Core\Theme\ThemeInitializationInterface $themeInitialization
   *   Builds the default theme to render in.
   * @param \Psr\Log\LoggerInterface $logger
   *   The scolta logger channel, for translations that fail to render.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityRepositoryInterface $entityRepository,
    private readonly Connection $database,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly MemoryCacheInterface $entityMemoryCache,
    private readonly RendererInterface $renderer,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly ThemeManagerInterface $themeManager,
    private readonly ThemeInitializationInterface $themeInitialization,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Count published entities without loading their field data.
   *
   * Runs a COUNT-only entity query so that gatherCount() is O(1) in memory.
   * Use this when you need the total before streaming with gather().
   *
   * @param string $entityType
   *   The entity type to query (e.g. 'node').
   * @param string $bundle
   *   The bundle to filter by, or empty string for the configured bundles of
   *   the type (all of them when none are configured).
   *
   * @return int
   *   Total count of published entities matching the given type and bundle.
   *
   * @since 1.0.0-rc1
   * @stability experimental
   */
  public function gatherCount(string $entityType, string $bundle): int {
    return $this->asAnonymous(function () use ($entityType, $bundle): int {
      $storage = $this->entityTypeManager->getStorage($entityType);
      $query = $storage->getQuery()
        ->accessCheck(TRUE)
        ->count();
      $this->publishedOnly($query, $entityType);
      $this->bundlesOnly($query, $entityType, $bundle);

      return (int) $query->execute();
    });
  }

  /**
   * Return changed timestamps for a batch of entity IDs without loading them.
   *
   * Runs a direct query against the entity's data table to retrieve only the
   * primary-key and 'changed' columns. This is O(batch) in DB round-trips and
   * O(1) in PHP memory compared to a full loadMultiple(). Entities whose type
   * does not have a 'changed' column return 0 as a safe default that forces a
   * full re-index.
   *
   * The data table holds one row per translation, and a save moves `changed`
   * only on the translations it touched, so the latest of them stands for the
   * entity.
   *
   * @param string $entityType
   *   The entity type identifier (e.g. 'node').
   * @param int[] $ids
   *   Entity IDs to look up.
   *
   * @return array<int, int>
   *   Map of entity ID → changed UNIX timestamp (0 on error or missing column).
   *
   * @since 1.0.0-rc1
   * @stability experimental
   */
  public function getEntityTimestamps(string $entityType, array $ids): array {
    return array_map(fn(array $version): int => $version['ts'], $this->entityVersions($entityType, $ids));
  }

  /**
   * The latest changed time and the translation languages of each entity.
   *
   * One SELECT over the data table, which holds a row per translation. A save
   * moves `changed` only on the translations it touched, so any one row would
   * miss a change made to another translation alone (unpublishing it, say);
   * the latest of them stands for the entity. Removing a translation moves no
   * surviving row at all, so the languages are returned too, and a manifest
   * record in a language the entity no longer has is not reused.
   *
   * @return array<int|string, array{ts: int, langs: array<string, true>|null}>
   *   Entity ID => latest changed time, and the translation languages (NULL
   *   for a type without a langcode column). Empty on error.
   */
  private function entityVersions(string $entityType, array $ids): array {
    if (empty($ids)) {
      return [];
    }

    try {
      $def = $this->entityTypeManager->getDefinition($entityType);
      $dataTable = $def->getDataTable() ?? $def->getBaseTable();
      if (!$dataTable) {
        return [];
      }
      $idKey = $def->getKey('id');
      $langcodeKey = $def->getKey('langcode') ?: NULL;

      $query = $this->database->select($dataTable, 'e')
        ->fields('e', array_filter([$idKey, 'changed', $langcodeKey]))
        ->condition($idKey, array_values($ids), 'IN');
      $versions = [];
      foreach ($query->execute() as $row) {
        $id = $row->{$idKey};
        $versions[$id]['ts'] = max($versions[$id]['ts'] ?? 0, (int) $row->changed);
        $versions[$id]['langs'] = $langcodeKey !== NULL
          ? ($versions[$id]['langs'] ?? []) + [(string) $row->{$langcodeKey} => TRUE]
          : NULL;
      }
      return $versions;
    }
    catch (\Throwable) {
      return [];
    }
  }

  /**
   * Translations of a warm candidate that their own grant rows hide.
   *
   * The ID query checks access the way an entity query does without a
   * language: for nodes, against the grant rows of the original language. A
   * translation can have rows of its own, and a grant change that hides only
   * it saves nothing, so the timestamp cannot tell. One access checked query
   * per language, over the entities of the page that have more than one
   * translation, asks for each language's own rows. A monolingual corpus runs
   * none, and neither does any type but node or a site where no module
   * implements hook_node_grants(): in core only node's query alter reads the
   * langcode metadata, and it does nothing without a grants module.
   *
   * @param string $entityType
   *   The entity type.
   * @param array $versions
   *   The page's entityVersions().
   *
   * @return array<int|string, array<string, true>>
   *   Entity ID => languages anonymous may not view by their grant rows.
   */
  private function hiddenTranslations(string $entityType, array $versions): array {
    if ($entityType !== 'node' || !$this->moduleHandler->hasImplementations('node_grants')) {
      return [];
    }
    $byLanguage = [];
    foreach ($versions as $id => $version) {
      if (count($version['langs'] ?? []) > 1) {
        foreach (array_keys($version['langs']) as $langcode) {
          $byLanguage[$langcode][] = $id;
        }
      }
    }
    if (!$byLanguage) {
      return [];
    }

    return $this->asAnonymous(function () use ($entityType, $byLanguage): array {
      $idKey = $this->entityTypeManager->getDefinition($entityType)->getKey('id');
      $hidden = [];
      foreach ($byLanguage as $langcode => $ids) {
        $visible = $this->entityTypeManager->getStorage($entityType)->getQuery()
          ->accessCheck(TRUE)
          ->addMetaData('langcode', (string) $langcode)
          ->condition($idKey, $ids, 'IN')
          ->execute();
        foreach (array_diff($ids, $visible) as $id) {
          $hidden[$id][(string) $langcode] = TRUE;
        }
      }
      return $hidden;
    });
  }

  /**
   * Gather indexable content as a generator that yields one item at a time.
   *
   * Walks the corpus with a keyset cursor: each page selects the rows whose ID
   * is greater than the last ID seen. IDs are fetched ID_PAGE_SIZE at a time
   * because an entity query costs the same whether it returns one row or five
   * hundred, while entities are still loaded LOAD_BATCH_SIZE at a time because
   * that is a memory bound. When a TimestampManifest is provided and $force is
   * false, an entity whose changed timestamp and access fingerprint match its
   * manifest entry is yielded as CachedContentReference objects without being
   * loaded; every ID page is filtered through an access checked query as
   * anonymous, so an entity whose grant rows deny anonymous is never reused.
   * Changed or new entities are loaded, rendered as anonymous and yielded as
   * ContentItem objects, and the manifest records them with their hash and
   * the access fingerprint.
   *
   * $force suppresses the skip, not the record: put() is also what marks an
   * entity seen, and pruneAndSave() deletes whatever was not seen.
   *
   * After each batch that loaded an entity, the process-local entity memory
   * cache and the access control handler's static cache are emptied so the
   * heap stays bounded regardless of corpus size.
   *
   * Callers must NOT convert this generator to an array — that restores
   * the pre-0.3.2 eager-load behaviour. Pass the generator directly to
   * IndexBuildOrchestrator::build() or ContentExporter::filterItems().
   *
   * @param string $entityType
   *   The entity type to query (e.g. 'node').
   * @param string $bundle
   *   The bundle to filter by, or empty string for the configured bundles of
   *   the type (all of them when none are configured).
   * @param string $siteName
   *   The site name used in the ContentItem metadata.
   * @param int|string|null $resumeFromId
   *   Restart the walk at this entity ID, inclusive, rather than at the first
   *   row. Used by --resume. It is an ID and not a row offset because those
   *   are different units: the build manifest counts pages, this cursor walks
   *   entities, and an entity yields one page per translation — so passing a
   *   page count here skipped the wrong rows by the translation factor, and
   *   on a monolingual corpus (where the two happen to agree) skipped rows
   *   whose pages were then renumbered. Inclusive because the entity at the
   *   boundary may have had only some of its translations committed; the
   *   caller drops the ones it already has.
   * @param \Tag1\Scolta\Index\TimestampManifest|null $manifest
   *   When provided, unchanged entities rendered under the current access
   *   fingerprint are yielded as CachedContentReference objects instead of
   *   being loaded.
   * @param bool $force
   *   When true, load every entity rather than trusting any manifest entry.
   *   Affects only what is READ: the manifest is still written, so a forced
   *   build leaves it primed for the next incremental one instead of emptying
   *   it at prune time.
   *
   * @return \Generator<\Tag1\Scolta\Export\ContentItem|\Tag1\Scolta\Index\CachedContentReference>
   *   Yields one ContentItem or CachedContentReference per published entity.
   *
   * @since 1.0.0-rc1
   * @stability experimental
   */
  public function gather(string $entityType, string $bundle, string $siteName, int|string|NULL $resumeFromId = NULL, ?TimestampManifest $manifest = NULL, bool $force = FALSE): \Generator {
    $storage = $this->entityTypeManager->getStorage($entityType);

    $idKey = $this->entityTypeManager->getDefinition($entityType)->getKey('id');

    // Keyset pagination: each page asks for the rows after the last ID seen
    // rather than skipping a growing offset. Measured on a 124k-row corpus the
    // deep-offset penalty was mild (55.7 ms at offset 0 against 59.2 ms at
    // offset 80,000), so this is not the O(m) fix it looks like. It pays for a
    // different reason: bounding the walk with `id > n` lets the planner range
    // scan the primary key, which measured 26.4 ms against 59.2 ms for the
    // equivalent offset query. The ascending-ID contract callers rely on is
    // unchanged; only the cursor's expression differs.
    $lastId = NULL;
    // The resume boundary is inclusive, so it seeds the first query with `>=`
    // and every later one advances with `>` as usual.
    $resumeBoundary = $resumeFromId !== NULL && $resumeFromId !== '' ? $resumeFromId : NULL;
    $fingerprint = $manifest !== NULL ? $this->accessFingerprint() : '';

    while (TRUE) {
      // The page is selected without access checking and then filtered through
      // publishedIds(), which is. Access checking the keyset query itself let
      // an access module's query alter defeat the primary key range scan: on
      // a 124k node corpus with Group, its joins and GROUP BY made every page
      // read and filesort all ~69,000 published rows (70-95 ms a page), where
      // the two queries together take about 2 ms.
      $query = $storage->getQuery()
        ->accessCheck(FALSE)
        ->range(0, self::ID_PAGE_SIZE)
        ->sort($idKey, 'ASC');
      $this->publishedOnly($query, $entityType);
      $this->bundlesOnly($query, $entityType, $bundle);
      if ($lastId !== NULL) {
        $query->condition($idKey, $lastId, '>');
      }
      elseif ($resumeBoundary !== NULL) {
        $query->condition($idKey, $resumeBoundary, '>=');
      }
      $candidates = $query->execute();
      if (empty($candidates)) {
        break;
      }

      // The query sorts ascending, so the last value is the high-water mark
      // this page advances the cursor to, whether or not anonymous may view
      // it.
      $lastId = end($candidates);
      $idPage = array_intersect($candidates, $this->publishedIds($entityType, $candidates));
      if (empty($idPage)) {
        continue;
      }

      // One version lookup per ID page rather than per load batch: a single
      // direct SELECT over the data table answers the skip question for every
      // row in the page. It runs under --force too, because these are the
      // timestamps written into the manifest and they have to come from the
      // same source a later build compares against. Without one,
      // buildContentItems() falls back to the changed time of the translation
      // it reads, which on a multilingual entity is not the latest one and
      // would never match again.
      [$versions, $hidden] = $this->pageVersions($entityType, $idPage, $manifest, $force);

      foreach (array_chunk($idPage, self::LOAD_BATCH_SIZE, TRUE) as $ids) {
        foreach ($this->gatherBatch($entityType, $ids, $versions, $hidden, $siteName, $manifest, $force, $fingerprint) as $item) {
          yield $item;
        }
      }
    }
  }

  /**
   * The versions of one ID page, and the translations hidden by their grants.
   *
   * @return array{0: array, 1: array}
   *   entityVersions() and hiddenTranslations() for the page; empty without a
   *   manifest, and no hidden translations when nothing will be reused.
   */
  private function pageVersions(string $entityType, array $ids, ?TimestampManifest $manifest, bool $force): array {
    if ($manifest === NULL) {
      return [[], []];
    }
    $versions = $this->entityVersions($entityType, $ids);
    return [$versions, $force ? [] : $this->hiddenTranslations($entityType, $versions)];
  }

  /**
   * A fingerprint of the build wide inputs to anonymous access.
   *
   * The sorted permissions and admin flag of the anonymous role: a direct
   * access change that saves no entity and touches no node grant row, rare
   * enough that re-rendering the corpus on it is affordable. The module list
   * is left out on purpose: most module changes do not touch access, and
   * re-rendering the corpus after every deploy that changes it would cost a
   * cold build. Each manifest record carries the fingerprint it was rendered
   * under, and a record from any other is not reused.
   */
  private function accessFingerprint(): string {
    $role = $this->configFactory->get('user.role.' . AccountInterface::ANONYMOUS_ROLE);
    $permissions = (array) $role->get('permissions');
    sort($permissions);
    return hash('xxh128', serialize([(bool) $role->get('is_admin'), $permissions]));
  }

  /**
   * Whether a manifest record can stand in for loading the entity.
   *
   * @param array|null $entry
   *   The manifest record, or NULL when the entity is new to the manifest.
   * @param array|null $version
   *   The entity's entityVersions() entry.
   * @param array<string, true> $hidden
   *   Its translations that their own grant rows hide from anonymous.
   */
  private function manifestEntryIsFresh(?array $entry, ?array $version, array $hidden): bool {
    // An entity that produced no page is loaded again: it may be one whose
    // pages access withheld last time, and with no record there is no
    // fingerprint to tell whether access is still the same.
    if ($entry === NULL || $version === NULL || $version['ts'] !== $entry['ts'] || $entry['items'] === []) {
      return FALSE;
    }

    // A record written before metadata joined the manifest would yield cached
    // references with an empty metadata array, silently dropping whatever
    // hook_scolta_content_item_alter() put there. Treat it as changed so the
    // entity is reloaded once and the record is rewritten with metadata.
    // array_key_exists(), not isset() or a falsy check: an item whose metadata
    // is legitimately empty must not be reloaded on every build forever.
    foreach ($entry['items'] as $itemData) {
      if (!array_key_exists('metadata', $itemData)) {
        return FALSE;
      }
      // A removed translation, or one whose grant rows now hide it.
      $langcode = (string) ($itemData['language'] ?? '');
      if (($version['langs'] !== NULL && !isset($version['langs'][$langcode])) || isset($hidden[$langcode])) {
        return FALSE;
      }
    }

    return TRUE;
  }

  /**
   * Whether every record of a manifest entry was rendered under $fingerprint.
   *
   * A record written before the fingerprint was recorded has none and never
   * matches, so the first build after an upgrade re-renders every entity.
   */
  private function renderedUnder(array $entry, string $fingerprint): bool {
    foreach ($entry['items'] as $itemData) {
      if (($itemData['access'] ?? NULL) !== $fingerprint) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Build a CachedContentReference from one manifest item record.
   */
  private function cachedReference(string $entityKey, array $itemData): CachedContentReference {
    return new CachedContentReference(
      entityKey: $entityKey,
      contentHash: $itemData['hash'],
      id: $itemData['id'],
      url: $itemData['url'],
      date: $itemData['date'],
      siteName: $itemData['siteName'],
      language: $itemData['language'],
      filters: $itemData['filters'] ?? [],
      sortable: $itemData['sortable'] ?? [],
      metadata: $itemData['metadata'] ?? [],
    );
  }

  /**
   * Gather ContentItems for an explicit list of entity IDs.
   *
   * Used by Batch API steps that receive pre-computed ID slices: every item
   * goes through the exact same per-entity pipeline as gather() — text-format
   * rendering, translations, field mappings, and the
   * hook_scolta_content_item_alter() hook — so batch-built indexes match
   * Drush-built ones.
   *
   * @param string $entityType
   *   The entity type to load (e.g. 'node').
   * @param int[] $ids
   *   Entity IDs to load and convert.
   * @param string $siteName
   *   The site name used in the ContentItem metadata.
   * @param \Tag1\Scolta\Index\TimestampManifest|null $manifest
   *   When provided, unchanged entities rendered under the current access
   *   fingerprint are yielded as CachedContentReference objects instead of
   *   being loaded, exactly as in gather().
   * @param bool $force
   *   When true, load every entity rather than trusting any manifest entry.
   *   Affects only what is READ: the manifest is still written, so a forced
   *   build leaves it primed for the next incremental one instead of emptying
   *   it at prune time.
   *
   * @return \Generator<\Tag1\Scolta\Export\ContentItem|\Tag1\Scolta\Index\CachedContentReference>
   *   Yields one ContentItem or CachedContentReference per published
   *   translation.
   *
   * @since 1.0.4
   * @stability experimental
   */
  public function gatherByIds(string $entityType, array $ids, string $siteName, ?TimestampManifest $manifest = NULL, bool $force = FALSE): \Generator {
    $fingerprint = $manifest !== NULL ? $this->accessFingerprint() : '';
    foreach (array_chunk($ids, self::ID_PAGE_SIZE) as $page) {
      // The same access checked filter gather() applies through its ID query:
      // only what is published, in a configured bundle and viewable by
      // anonymous under its grant rows goes on.
      $allowed = array_intersect($page, $this->publishedIds($entityType, $page));
      [$versions, $hidden] = $this->pageVersions($entityType, $allowed, $manifest, $force);
      foreach (array_chunk($allowed, self::LOAD_BATCH_SIZE) as $batch) {
        foreach ($this->gatherBatch($entityType, $batch, $versions, $hidden, $siteName, $manifest, $force, $fingerprint) as $item) {
          yield $item;
        }
      }
    }
  }

  /**
   * Gather one load batch of IDs that passed the access checked ID filter.
   *
   * Entities with a fresh manifest record rendered under $fingerprint are
   * yielded from it without loading; the rest are loaded, rendered as
   * anonymous and recorded.
   *
   * @param string $entityType
   *   The entity type ID.
   * @param array<int|string> $ids
   *   Candidate entity IDs.
   * @param array<int|string, array{ts: int, langs: array<string, true>|null}> $versions
   *   Latest changed timestamp and translation languages keyed by entity ID.
   * @param array<int|string, array<string, true>> $hidden
   *   Languages hidden by grants, keyed by entity ID.
   * @param string $siteName
   *   The site name for item metadata.
   * @param \Tag1\Scolta\Index\TimestampManifest|null $manifest
   *   The manifest to read and update, when enabled.
   * @param bool $force
   *   Whether to render even if the cached entry is fresh.
   * @param string $fingerprint
   *   The fingerprint of the anonymous role's access configuration.
   *
   * @return \Generator<\Tag1\Scolta\Export\ContentItem|\Tag1\Scolta\Index\CachedContentReference>
   *   Fresh items and reusable references for this batch.
   */
  private function gatherBatch(string $entityType, array $ids, array $versions, array $hidden, string $siteName, ?TimestampManifest $manifest, bool $force, string $fingerprint): \Generator {
    $toLoad = [];
    foreach ($ids as $id) {
      if ($manifest !== NULL && !$force) {
        $key = self::entityKey($entityType, $id);
        $entry = $manifest->get($key);
        if ($entry !== NULL && !$this->renderedUnder($entry, $fingerprint)) {
          $this->reportAccessChange($fingerprint);
        }
        elseif ($this->manifestEntryIsFresh($entry, $versions[$id] ?? NULL, $hidden[$id] ?? [])) {
          foreach ($entry['items'] as $itemData) {
            yield $this->cachedReference($key, $itemData);
          }
          continue;
        }
      }
      $toLoad[] = $id;
    }
    if (!$toLoad) {
      return;
    }

    $entities = $this->asAnonymous(fn() => $this->entityTypeManager->getStorage($entityType)->loadMultiple($toLoad));
    try {
      // array_shift releases each entity from $entities before its items are
      // yielded: the generator pauses at every yield, and would otherwise hold
      // the whole batch in its frame.
      while ($entities) {
        $entity = array_shift($entities);
        if (!$entity instanceof FieldableEntityInterface) {
          continue;
        }
        $key = self::entityKey($entityType, $entity->id());
        $timestamp = (int) ($versions[$entity->id()]['ts'] ?? 0);
        [$items, $timestamp] = $this->asAnonymous(fn() => $this->buildContentItems($entity, $siteName, $timestamp));
        unset($entity);
        $records = [];
        foreach ($items as $item) {
          if ($manifest !== NULL) {
            $records[] = [
              'hash' => PhpIndexer::contentHash($item),
              'id' => $item->id,
              'url' => $item->url,
              'date' => $item->date,
              'siteName' => $item->siteName,
              'language' => $item->language,
              'filters' => $item->filters,
              'sortable' => $item->sortable,
              'metadata' => $item->metadata,
              'access' => $fingerprint,
            ];
          }
          yield $item;
        }
        // Recorded on every build, --force included, and recorded empty too:
        // an empty record replaces one whose pages anonymous may no longer
        // view, which a later plain build would otherwise reuse.
        $manifest?->put($key, $timestamp, $records);
      }
    }
    finally {
      // A hydrated node is 50 to 200 KB and the entity memory cache would
      // otherwise hold the whole corpus by the end of a build; the access
      // control handlers keep one result per translation checked, of this
      // type and of every type a mapped reference pointed at. All are
      // process local. Nothing shared with web requests is invalidated: the
      // storage's resetCache() would also purge the persistent cache.entity
      // bin, and every page request would reload its entities.
      $this->entityMemoryCache->deleteAll();
      foreach ([$entityType => TRUE] + $this->referencedTypes as $type => $unused) {
        $this->entityTypeManager->getAccessControlHandler($type)->resetCache();
      }
      $this->referencedTypes = [];
    }
  }

  /**
   * Say once per access fingerprint why unchanged entities are rendered again.
   */
  private function reportAccessChange(string $fingerprint): void {
    if ($this->reportedFingerprint !== $fingerprint) {
      $this->reportedFingerprint = $fingerprint;
      $this->logger->notice('Re-rendering indexed content as --force would: the anonymous role\'s permissions changed since it was indexed, or it was indexed before access was recorded.');
    }
  }

  /**
   * The content item IDs the gatherer would produce for an entity.
   *
   * One ID per translation, using the same rule as the gathering pipeline.
   * The queue payload carries these so the worker can stage exactly the pages
   * an edit touched, and the page-table ledger keys its ordinals by the very
   * same strings — a second copy of this rule anywhere else would orphan
   * pages the moment the two drifted, so callers must use this method rather
   * than rebuilding the ID by hand.
   *
   * Every translation is listed regardless of whether it currently has body
   * content. A translation whose body was just emptied yields no ContentItem,
   * and the caller needs the difference between "expected" and "produced" to
   * know that its page has to be removed from the index.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to derive IDs for.
   *
   * @return string[]
   *   The content item IDs, or an empty array for a non-fieldable entity.
   *
   * @since 1.2.0
   * @stability experimental
   */
  public function itemIdsFor(EntityInterface $entity): array {
    if (!$entity instanceof FieldableEntityInterface) {
      return [];
    }

    $languages = $entity->getTranslationLanguages();
    $count = count($languages);

    $itemIds = [];
    foreach (array_keys($languages) as $langcode) {
      $itemIds[] = self::itemId($entity->getEntityTypeId(), (string) $entity->id(), (string) $langcode, $count);
    }

    return $itemIds;
  }

  /**
   * Filter a list of entity IDs down to the ones that are still indexable.
   *
   * Only published entities of the configured bundles are ever yielded by
   * gather(). A caller working from an explicit ID list — a queue payload, a
   * batch slice — has no such filter, and an unpublish arrives as an ordinary
   * update, so without this the unpublished node is re-gathered and stays in
   * the index.
   *
   * @param string $entityType
   *   The entity type to query (e.g. 'node').
   * @param array $ids
   *   Candidate entity IDs.
   *
   * @return string[]
   *   The subset of $ids that is published and in a configured bundle, in
   *   ascending ID order.
   *
   * @since 1.2.0
   * @stability experimental
   */
  public function publishedIds(string $entityType, array $ids): array {
    if (empty($ids)) {
      return [];
    }

    return $this->asAnonymous(function () use ($entityType, $ids): array {
      $definition = $this->entityTypeManager->getDefinition($entityType);
      $idKey = $definition->getKey('id');

      $query = $this->entityTypeManager->getStorage($entityType)->getQuery()
        ->accessCheck(TRUE)
        ->condition($idKey, array_values($ids), 'IN')
        ->sort($idKey, 'ASC');
      $this->publishedOnly($query, $entityType);
      $this->bundlesOnly($query, $entityType, '');

      return array_values($query->execute());
    });
  }

  /**
   * Every published entity ID of a type, optionally narrowed to one bundle.
   *
   * The bundle-wide counterpart of publishedIds(), using the same published
   * and bundle filters the build walk uses.
   *
   * @param string $entityType
   *   The entity type to query (e.g. 'node').
   * @param string $bundle
   *   A bundle to restrict to, or '' for the type's configured bundles.
   *
   * @return string[]
   *   Published entity IDs in ascending ID order.
   *
   * @since 1.5.0
   * @stability experimental
   */
  public function publishedIdsInBundle(string $entityType, string $bundle = ''): array {
    return $this->asAnonymous(function () use ($entityType, $bundle): array {
      $idKey = $this->entityTypeManager->getDefinition($entityType)->getKey('id');
      $query = $this->entityTypeManager->getStorage($entityType)->getQuery()
        ->accessCheck(TRUE)
        ->sort($idKey, 'ASC');
      $this->publishedOnly($query, $entityType);
      $this->bundlesOnly($query, $entityType, $bundle);

      return array_values($query->execute());
    });
  }

  /**
   * The entity's type key, 'node:lesson': entity type ID and bundle.
   *
   * Written to every fragment as the `type` meta value so a per-type ranking
   * boost (scolta.settings: scoring.metadata_boosts) has something to key on
   * that never collides across entity types. Same separator as itemId(). A
   * type without bundles yields its bundle() fallback, the entity type ID
   * ('user:user').
   */
  public static function typeKey(EntityInterface $entity): string {
    return $entity->getEntityTypeId() . ':' . $entity->bundle();
  }

  /**
   * The indexed page ID for one translation of an entity.
   *
   * Namespaced with the entity type ID ('node:42', 'group:42') because entity
   * types share an ID space and node 42 and group 42 would otherwise claim the
   * same page. English translations and single-language entities carry no
   * langcode suffix; other languages get -{langcode} ('node:42-es').
   */
  private static function itemId(string $entityType, string $entityId, string $langcode, int $translationCount): string {
    $id = self::entityKey($entityType, $entityId);
    return ($langcode === 'en' || $translationCount === 1)
      ? $id
      : $id . '-' . $langcode;
  }

  /**
   * The key an entity is recorded under in the timestamp manifest.
   *
   * Same namespacing as itemId(): 'type:id'.
   */
  private static function entityKey(string $entityType, int|string $entityId): string {
    return $entityType . ':' . $entityId;
  }

  /**
   * The entity type and entity ID an indexed page ID belongs to.
   *
   * The inverse of itemId(). Used to route ledger rows back to the entity walk
   * that produced them, so a resumed build seeks each type's cursor.
   *
   * @param string $itemId
   *   An indexed page ID ('node:42', 'group:42-es').
   *
   * @return array{0: string, 1: string}|null
   *   The entity type ID and the entity ID, or NULL for an ID that does not
   *   follow the rule (one written by a release that indexed nodes only).
   *
   * @since 1.4.1
   * @stability experimental
   */
  public static function parseItemId(string $itemId): ?array {
    if (!str_contains($itemId, ':')) {
      return NULL;
    }
    [$entityType, $rest] = explode(':', $itemId, 2);
    // 'node:42-es' is entity 42.
    return [$entityType, (string) strtok($rest, '-')];
  }

  /**
   * Where a resumed build restarts its entity walk, per entity type.
   *
   * The ledger holds one row per *page* a build committed, keyed by the
   * content item ID the gatherer produced ('node:42' for a single-language
   * node, 'node:42-es' for a translation, 'group:42' for a group). The walk
   * is over *entities*, one walk per type, so each type's cursor is the
   * highest entity its rows mention. It is used inclusively, because that
   * entity may have had only some of its translations committed before the
   * memory limit hit; the orchestrator drops the ones already indexed.
   *
   * Returns an empty array when the ledger is empty or holds an ID this
   * cannot read as an entity ID, in which case the build re-reads from the
   * start — slower, and never wrong.
   *
   * @param iterable<string> $seenItemIds
   *   The item IDs the ledger recorded for the interrupted build
   *   (PageTableLedger::seenIdsThisBuild()).
   *
   * @return array<string, int>
   *   Entity type ID => the entity ID to resume at.
   *
   * @since 1.4.1
   * @stability experimental
   */
  public static function resumeCursors(iterable $seenItemIds): array {
    $highest = [];

    foreach ($seenItemIds as $itemId) {
      $parsed = self::parseItemId($itemId);
      // Anything without a type prefix or a numeric ID is not an ID this walk
      // can seek to.
      if ($parsed === NULL || !ctype_digit($parsed[1])) {
        return [];
      }
      [$entityType, $entityId] = $parsed;
      $highest[$entityType] = max($highest[$entityType] ?? 0, (int) $entityId);
    }

    return $highest;
  }

  /**
   * The entity types and bundles the index covers.
   *
   * Read from scolta.settings: entity_types, a sequence keyed by entity type
   * ID whose values list the bundles to index; an empty list means every
   * bundle of that type. Every consumer of the list — the build command's
   * default scope, the rebuild worker, the auto-rebuild entity hooks and the
   * settings form — reads it from here so they cannot disagree about what is
   * indexed.
   *
   * @return array<string, string[]>
   *   Entity type ID => bundles; ['node' => []] when nothing is configured.
   *
   * @since 1.4.1
   * @stability experimental
   */
  public function entityTypes(): array {
    $configured = $this->configFactory->get('scolta.settings')->get('entity_types');
    $types = [];
    foreach (is_array($configured) ? $configured : [] as $key => $value) {
      // A plain list entry ('- node') names a type with every bundle.
      if (is_int($key) && is_string($value)) {
        $types[$value] = [];
      }
      elseif (is_string($key)) {
        $types[$key] = array_values(array_filter((array) $value, 'is_string'));
      }
    }

    return $types ?: ['node' => []];
  }

  /**
   * Whether an entity is of a configured type and bundle.
   *
   * @since 1.4.1
   * @stability experimental
   */
  public function isIndexable(EntityInterface $entity): bool {
    $bundles = $this->entityTypes()[$entity->getEntityTypeId()] ?? NULL;
    return $bundles !== NULL && ($bundles === [] || in_array($entity->bundle(), $bundles, TRUE));
  }

  /**
   * Restrict a query to one bundle, or to the type's configured bundles.
   *
   * @param \Drupal\Core\Entity\Query\QueryInterface $query
   *   The entity query.
   * @param string $entityType
   *   The entity type being queried.
   * @param string $bundle
   *   An explicit bundle, or empty string for the configured ones.
   */
  private function bundlesOnly(QueryInterface $query, string $entityType, string $bundle): void {
    $bundleKey = $this->entityTypeManager->getDefinition($entityType)->getKey('bundle');
    if (!$bundleKey) {
      return;
    }
    $bundles = $bundle !== '' ? [$bundle] : ($this->entityTypes()[$entityType] ?? []);
    if ($bundles !== []) {
      $query->condition($bundleKey, $bundles, 'IN');
    }
  }

  /**
   * Restrict a query to published entities, where the type has that notion.
   *
   * @param \Drupal\Core\Entity\Query\QueryInterface $query
   *   The entity query.
   * @param string $entityType
   *   The entity type being queried.
   */
  private function publishedOnly(QueryInterface $query, string $entityType): void {
    $publishedKey = $this->entityTypeManager->getDefinition($entityType)->getKey('published');
    if ($publishedKey) {
      $query->condition($publishedKey, 1);
    }
  }

  /**
   * Run index queries and item construction with the public visitor's access.
   */
  private function asAnonymous(callable $callback): mixed {
    $this->accountSwitcher->switchTo(new AnonymousUserSession());
    try {
      return $callback();
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

  /**
   * The view mode each entity is rendered in for the index.
   *
   * A bundle without an enabled display for it renders with its default
   * display (EntityViewDisplay::collectRenderDisplays()).
   */
  private function viewMode(): string {
    return (string) ($this->configFactory->get('scolta.settings')->get('view_mode') ?: 'search_index');
  }

  /**
   * The plain text of one translation as it renders in the view mode.
   *
   * Rendered as the anonymous user, so a field anonymous visitors may not
   * view is never indexed whoever runs the build (drush, cron, an admin's
   * batch), and in the site's default theme, so the front end theme's
   * templates and components apply under the admin theme or on the CLI.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $translation
   *   The translation to render.
   * @param string $langcode
   *   Its language.
   *
   * @return string
   *   The rendered text, whitespace collapsed; '' when it renders nothing.
   */
  private function renderedText(FieldableEntityInterface $translation, string $langcode): string {
    $previousTheme = $this->themeManager->getActiveTheme();
    try {
      $defaultTheme = (string) $this->configFactory->get('system.theme')->get('default');
      $this->themeManager->setActiveTheme($this->themeInitialization->getActiveThemeByName($defaultTheme));

      $build = $this->entityTypeManager->getViewBuilder($translation->getEntityTypeId())
        ->view($translation, $this->viewMode(), $langcode);
      // Without keys there is no render cache entry for the entity itself: a
      // full build would otherwise leave one per entity that no page request
      // reads.
      unset($build['#cache']['keys']);
      $html = (string) $this->renderer->renderInIsolation($build);
    }
    finally {
      $this->themeManager->setActiveTheme($previousTheme);
    }

    return $this->visibleText($html);
  }

  /**
   * Extract visible text from rendered HTML.
   */
  private function visibleText(string $html): string {
    // Script and style bodies are code, not prose. Adjacent tags separate
    // words, as tags do in core search and Search API: compact templates emit
    // "</h3><p>" side by side, and stripping the tags alone glues the words.
    $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? '';
    $text = PlainTextOutput::renderFromHtml(str_replace('><', '> <', $html));
    return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
  }

  /**
   * Build the ContentItems for one entity — the single conversion pipeline.
   *
   * Yields every translation as a separate indexed page, its text rendered in
   * the configured view mode, applies the configured field_mappings, and
   * invokes hook_scolta_content_item_alter(). Every
   * gathering entry point (gather(), gatherByIds()) funnels through here.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The loaded entity.
   * @param string $siteName
   *   The site name used in the ContentItem metadata.
   * @param int $entityTs
   *   Known changed timestamp, or 0 to derive it from the entity.
   *
   * @return array{0: \Tag1\Scolta\Export\ContentItem[], 1: int}
   *   The content items for all translations, and the resolved timestamp.
   */
  private function buildContentItems(FieldableEntityInterface $entity, string $siteName, int $entityTs): array {
    $items = [];

    foreach ($entity->getTranslationLanguages() as $langcode => $language) {
      $translation = $entity->getTranslation($langcode);

      // The entity query only asks whether any translation is published; the
      // flag is per translation, and an unpublished one must not be indexed.
      if ($translation instanceof EntityPublishedInterface && !$translation->isPublished()) {
        continue;
      }

      if (!$translation->access('view') || !$this->labelIsViewable($translation)) {
        continue;
      }

      // The text is what the view mode shows, as Drupal's search module and
      // Search API index it, so prose in any field or in a component tree
      // (Canvas pages) is found without naming where each bundle keeps it.
      try {
        $body = $this->renderedText($translation, (string) $langcode);
      }
      catch (\Throwable $e) {
        // One broken template or formatter must not stop the whole build.
        $this->logger->warning('Skipped @type @id (@langcode) in the index: rendering it failed: @message', [
          '@type' => $entity->getEntityTypeId(),
          '@id' => $entity->id(),
          '@langcode' => $langcode,
          '@message' => $e->getMessage(),
        ]);
        continue;
      }

      if ($body === '') {
        continue;
      }

      $date = '';
      if ($translation->hasField('changed') && $translation->get('changed')->access('view')) {
        $changed = (int) $translation->get('changed')->value;
        $date = date('Y-m-d', $changed);
        if ($entityTs === 0) {
          $entityTs = $changed;
        }
      }

      $languages = $entity->getTranslationLanguages();
      $itemId = self::itemId($entity->getEntityTypeId(), (string) $entity->id(), (string) $langcode, count($languages));

      $contentItem = new ContentItem(
        id: $itemId,
        title: $translation->label() ?: 'Untitled',
        bodyHtml: $body,
        url: $translation->toUrl()->toString(),
        date: $date,
        siteName: $siteName,
        language: $langcode,
        metadata: ['type' => self::typeKey($entity)],
      );

      $fieldMappings = $this->configFactory->get('scolta.settings')->get('field_mappings') ?? [];
      $autoSortable = $contentItem->sortable;
      $autoFilters = $contentItem->filters;

      foreach ($fieldMappings['sortable'] ?? [] as $fieldName => $dimension) {
        if ($translation->hasField($fieldName) && !$translation->get($fieldName)->isEmpty()) {
          $value = $this->resolveSortValue($translation->get($fieldName), $langcode);
          if ($value !== NULL) {
            $autoSortable[$dimension] = $value;
          }
        }
      }

      foreach ($fieldMappings['filters'] ?? [] as $fieldName => $dimension) {
        if ($translation->hasField($fieldName) && !$translation->get($fieldName)->isEmpty()) {
          $value = $this->resolveFilterValue($translation->get($fieldName), $langcode);
          if ($value !== NULL) {
            $autoFilters[$dimension] = $value;
          }
        }
      }

      if ($autoSortable !== $contentItem->sortable || $autoFilters !== $contentItem->filters) {
        $contentItem = $contentItem->cloneWith([
          'sortable' => $autoSortable,
          'filters' => $autoFilters,
        ]);
      }

      $this->moduleHandler->alter('scolta_content_item', $contentItem, $translation);

      $items[] = $contentItem;
    }

    return [$items, $entityTs];
  }

  /**
   * Check access to the field supplying an entity label.
   */
  private function labelIsViewable(EntityInterface $entity): bool {
    if (!$entity->access('view label')) {
      return FALSE;
    }
    $field = $entity->getEntityType()->getKey('label');
    return !$field || !$entity instanceof FieldableEntityInterface || $entity->get($field)->access('view');
  }

  /**
   * Returns the first mapped value in field delta order for sorting.
   */
  private function resolveSortValue(FieldItemListInterface $fieldItemList, string $langcode): string|int|float|null {
    foreach ($this->mappedFieldValues($fieldItemList, $langcode) as $value) {
      return $value;
    }
    return NULL;
  }

  /**
   * Collects filter values, keeping single values scalar.
   *
   * @return list<string|int|float>|string|int|float|null
   *   The values to index, or NULL if the dimension has no value.
   */
  private function resolveFilterValue(FieldItemListInterface $fieldItemList, string $langcode): array|string|int|float|null {
    $values = iterator_to_array($this->mappedFieldValues($fieldItemList, $langcode), FALSE);
    return count($values) > 1 ? $values : ($values[0] ?? NULL);
  }

  /**
   * Yields the distinct, non-NULL mapped values an anonymous visitor may view.
   *
   * Nothing is yielded when the field itself is not viewable. References
   * yield the nonempty labels of viewable targets in the page's language;
   * formatted text yields its visible text; other fields yield each item's
   * value cast to its field type. Duplicates, such as two references to one
   * term or decimals 1.5 and 1.50, are yielded once, because the index writers
   * would otherwise count the page twice under that filter value.
   *
   * @return \Generator<int, string|int|float>
   *   Mapped values in field delta order.
   */
  private function mappedFieldValues(FieldItemListInterface $fieldItemList, string $langcode): \Generator {
    if (!$fieldItemList->access('view')) {
      return;
    }
    $fieldType = $fieldItemList->getFieldDefinition()->getType();
    $isReference = in_array($fieldType, ['entity_reference', 'entity_reference_revisions'], TRUE);
    $isText = in_array($fieldType, ['text', 'text_long', 'text_with_summary'], TRUE);
    $seen = [];
    foreach ($fieldItemList as $item) {
      if ($isReference) {
        if (!$item->entity) {
          continue;
        }
        $target = $this->entityRepository->getTranslationFromContext($item->entity, $langcode);
        $this->referencedTypes[$target->getEntityTypeId()] = TRUE;
        if (!$target->access('view') || !$this->labelIsViewable($target)) {
          continue;
        }
        $value = (string) $target->label();
        if ($value === '') {
          continue;
        }
      }
      elseif ($isText) {
        $value = $this->visibleText((string) $item->get('processed')->getValue());
        if ($value === '') {
          continue;
        }
      }
      else {
        if ($item->value === NULL) {
          continue;
        }
        $value = match ($fieldType) {
          'integer' => (int) $item->value,
          'decimal', 'float' => (float) $item->value,
          default => (string) $item->value,
        };
      }
      if (!isset($seen[(string) $value])) {
        $seen[(string) $value] = TRUE;
        yield $value;
      }
    }
  }

}
