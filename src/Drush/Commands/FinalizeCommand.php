<?php

declare(strict_types=1);

namespace Drupal\scolta\Drush\Commands;

use Drupal\scolta\Command\FinalizeCommand as ConsoleCommand;
use Drupal\scolta\Drush\DrushCommandTrait;

/**
 * Registers \Drupal\scolta\Command\FinalizeCommand with Drush 13.
 *
 * Drupal's `dr` discovers that class itself.
 *
 * @internal
 */
final class FinalizeCommand {

  use DrushCommandTrait;

  private const COMMAND = ConsoleCommand::class;

}
