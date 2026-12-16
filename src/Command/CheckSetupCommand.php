<?php

declare(strict_types=1);

namespace Drupal\scolta\Command;

use Drupal\scolta\Service\ScoltaAiService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tag1\Scolta\SetupCheck;

/**
 * Verifies Scolta dependencies and configuration.
 *
 * Checks PHP version, runtime requirements, and AI key.
 *
 * @internal
 */
#[AsCommand(
  name: self::NAME,
  description: 'Verify Scolta dependencies and configuration.',
  aliases: ['scs'],
)]
class CheckSetupCommand {

  public const string NAME = 'scolta:check-setup';

  public function __construct(
    protected readonly ScoltaAiService $aiService,
  ) {}

  /**
   * Runs the checks and prints one line per check, then a verdict.
   *
   * Exits 0 either way, as the Drush command it replaces did; the verdict
   * line says whether a critical check failed.
   */
  public function __invoke(InputInterface $input, OutputInterface $output): int {
    $io = new SymfonyStyle($input, $output);
    $results = SetupCheck::run(
      aiApiKey: $this->aiService->getApiKey(),
      // The AI-key row names the source and reports an overridden Amazee.ai
      // credential, from the same resolution the settings form and /health
      // read (scolta-php#252).
      resolvedKey: $this->aiService->resolveApiKey(),
    );

    foreach ($results as $r) {
      $icon = match ($r['status']) {
        'pass' => '[OK]',
        'warn' => '[!!]',
        'fail' => '[FAIL]',
        default => '[??]',
      };
      $io->writeln("{$icon} {$r['name']}: {$r['message']}");
    }

    if (SetupCheck::exitCode($results) === 0) {
      $io->success('All critical checks passed.');
    }
    else {
      $io->error('One or more critical checks failed.');
    }
    return Command::SUCCESS;
  }

}
