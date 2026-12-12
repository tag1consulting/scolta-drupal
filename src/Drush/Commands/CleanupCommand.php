<?php

declare(strict_types=1);

namespace Drupal\scolta\Drush\Commands;

use Drupal\scolta\Command\CleanupCommand as ConsoleCommand;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Command\Command;

/**
 * Registers \Drupal\scolta\Command\CleanupCommand with Drush.
 *
 * Drupal's `dr` discovers that class itself and registers it as a service;
 * Drush looks only here, so this wraps the service in a Command.
 *
 * @internal
 */
final class CleanupCommand extends Command {

  use AutowireTrait;

  public function __construct(ConsoleCommand $command) {
    parent::__construct(NULL, $command);
  }

}
