<?php

declare(strict_types=1);

namespace Drupal\scolta\Drush\Commands;

use Drupal\scolta\Command\CheckSetupCommand as ConsoleCommand;
use Drupal\scolta\Drush\DrushCommandTrait;

/**
 * Registers \Drupal\scolta\Command\CheckSetupCommand with Drush 13.
 *
 * Drupal's `dr` discovers that class itself.
 *
 * @internal
 */
final class CheckSetupCommand {

  use DrushCommandTrait;

  private const COMMAND = ConsoleCommand::class;

}
