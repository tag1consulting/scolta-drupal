<?php

declare(strict_types=1);

namespace Drupal\Tests\scolta\Kernel;

/**
 * Builds scolta:build from a kernel test's container.
 */
trait BuildCommandTrait {

  /**
   * The constructor arguments of BuildCommand, from the test's container.
   *
   * @return array<int, object>
   *   The arguments, in order; a test double subclass takes them too.
   */
  protected function buildCommandArguments(): array {
    return [
      $this->container->get('scolta.index_build_runner'),
      $this->container->get('scolta.content_gatherer'),
      $this->container->get('scolta.ai_service'),
      $this->container->get('cache_tags.invalidator'),
      $this->container->get('cache.scolta'),
      $this->container->get('logger.channel.scolta'),
    ];
  }

}
