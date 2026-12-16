<?php

declare(strict_types=1);

namespace Drupal\scolta\Drush\Commands;

use Drupal\scolta\Command\FinalizeCommand as ConsoleCommand;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Command\Command;

/**
 * Registers \Drupal\scolta\Command\FinalizeCommand with Drush.
 *
 * Drupal's `dr` discovers that class itself and registers it as a service;
 * Drush looks only here, so this wraps the service in a Command.
 *
 * @internal
 */
final class FinalizeCommand extends Command {

  use AutowireTrait;

  public function __construct(ConsoleCommand $command) {
    parent::__construct(NULL, $command);
  }

}
