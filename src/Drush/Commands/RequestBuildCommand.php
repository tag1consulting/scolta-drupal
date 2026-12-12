<?php

declare(strict_types=1);

namespace Drupal\scolta\Drush\Commands;

use Drupal\scolta\Command\RequestBuildCommand as ConsoleCommand;
use Drupal\scolta\Drush\DrushCommandTrait;

/**
 * Registers \Drupal\scolta\Command\RequestBuildCommand with Drush 13.
 *
 * Drupal's `dr` discovers that class itself.
 *
 * @internal
 */
final class RequestBuildCommand {

  use DrushCommandTrait;

  private const COMMAND = ConsoleCommand::class;

}
