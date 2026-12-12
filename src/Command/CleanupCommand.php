<?php

declare(strict_types=1);

namespace Drupal\scolta\Command;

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
use Tag1\Scolta\Index\RetiredIndexTrash;
use Tag1\Scolta\Storage\FilesystemDriver;

/**
 * Deletes retired index directories left by index builds.
 *
 * @internal
 */
#[AsCommand(
  name: self::NAME,
  description: 'Delete retired index directories left by index builds.',
  aliases: ['scu'],
  usages: [
    self::NAME,
    self::NAME . ' --dry-run',
  ],
  help: <<<'HELP'
    Publishing a new index renames the previous one to a .scolta-trash-*
    directory next to pagefind/ and returns. Deleting it inline, or sweeping
    right after publishing, made a finished build look hung for minutes to hours
    on NFS-backed file storage. This command and the cron sweep delete that
    trash; the next build's bounded pre-build sweep is the backstop for a site
    running neither. Always safe: the live index is never touched, and a
    directory that cannot be deleted is left for the next run.

    A stale .scolta-old left by a swap that died partway is retired to trash
    first, so it is cleaned up here too. .scolta-new and .scolta-building are
    left alone: they may belong to a build that is running right now.
    HELP,
)]
class CleanupCommand {

  public const string NAME = 'scolta:cleanup';

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly IndexBuildRunner $runner,
    #[Autowire(service: 'logger.channel.scolta')]
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * Deletes the retired index directories, or lists them under --dry-run.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Option('List the directories that would be deleted without deleting anything.')]
    bool $dryRun = FALSE,
  ): int {
    $io = new SymfonyStyle($input, $output);
    $configuredDir = $this->configFactory->get('scolta.settings')->get('pagefind.output_dir') ?? 'public://scolta-pagefind';
    $outputDir = $this->runner->resolvePath($configuredDir);
    // resolvePath() hands back the URI it was given when the wrapper is
    // missing or has no real path — a private:// output dir on a site with no
    // private file system, say. Handing that to RetiredIndexTrash gets an
    // `InvalidArgumentException: Stream wrappers are not allowed in file paths`
    // out of scolta-php's FilesystemDriver, which names neither the setting at
    // fault nor its value. hook_cron() already refuses to run on a directory it
    // could not resolve; this is the same refusal, said out loud.
    //
    // The test is "resolution changed nothing", not "the result has a
    // scheme": a wrapper may resolve to another stream (KernelTestBase's
    // public:// resolves to vfs://). Only the unresolved value is a problem.
    if ($outputDir === $configuredDir && str_contains($configuredDir, '://')) {
      throw new \RuntimeException(sprintf(
        'Could not resolve pagefind.output_dir (%s) to a filesystem path, so no retired index directory can be found or deleted. Check that the stream wrapper it names is available on this site.',
        $configuredDir
      ));
    }
    $outputDir = rtrim($outputDir, '/');
    // The orchestrator publishes to <output_dir>/pagefind and normalizes a
    // config value that already carries the suffix; trash sits beside the
    // published directory, so mirror that normalization here.
    if (str_ends_with($outputDir, '/pagefind')) {
      $outputDir = substr($outputDir, 0, -strlen('/pagefind'));
    }

    $trash = new RetiredIndexTrash(new FilesystemDriver(), $outputDir);

    // A `.scolta-old` corpse from an interrupted swap becomes trash too. If a
    // swap is retiring the previous index this very moment, taking the
    // directory out from under it is harmless — it was headed to trash anyway.
    //
    // Not under --dry-run: retire() renames the directory, and an operator
    // running a dry run to decide whether to run the real thing has been told
    // the option deletes nothing. It is reported as pending instead.
    $oldDir = $outputDir . '/.scolta-old';
    $oldDirPending = file_exists($oldDir);
    if ($oldDirPending && !$dryRun) {
      $trash->retire($oldDir);
    }

    $dirs = $trash->trashDirs();
    if ($oldDirPending && $dryRun) {
      $dirs[] = $oldDir;
    }

    if ($dirs === []) {
      $io->success('No retired index directories to delete.');
      return Command::SUCCESS;
    }

    if ($dryRun) {
      $io->text('Would delete:');
      $io->listing($dirs);
      return Command::SUCCESS;
    }

    $trash->sweep($this->logger);
    $remaining = count($trash->trashDirs());
    if ($remaining === 0) {
      $io->success(sprintf('Deleted %d retired index director%s.', count($dirs), count($dirs) === 1 ? 'y' : 'ies'));
      return Command::SUCCESS;
    }
    $io->warning(sprintf('%d retired index director%s could not be deleted; run %s again later.', $remaining, $remaining === 1 ? 'y' : 'ies', self::NAME));
    return Command::SUCCESS;
  }

}
