<?php

declare(strict_types=1);

namespace Drupal\scolta\Drush;

use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hands one of Scolta's Console commands to Drush 13.
 *
 * The commands live in src/Command, where Drupal's `dr` discovers them and
 * autowires their constructors. Drush 13 looks in src/Drush/Commands instead,
 * so each command has a slim class there that uses this trait and names the
 * command in a COMMAND constant. Drush calls create(), which autowires the
 * command from Drush's container the way `dr` would and wraps it in a Symfony
 * Command; Symfony reads its #[AsCommand] and __invoke() attributes.
 *
 * @internal
 */
trait DrushCommandTrait {

  /**
   * Builds the command, autowired from Drush's container.
   *
   * Drush's container resolves Drupal's services too. A constructor parameter
   * is resolved by its #[Autowire] service ID, or else by its type.
   */
  public static function create(ContainerInterface $container): Command {
    $class = self::COMMAND;
    $args = [];
    foreach ((new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
      $type = $parameter->getType();
      $id = $type instanceof \ReflectionNamedType ? $type->getName() : '';
      foreach ($parameter->getAttributes(Autowire::class) as $attribute) {
        $id = (string) $attribute->newInstance()->value;
      }
      if ($id !== '' && $container->has($id)) {
        $args[] = $container->get($id);
      }
      elseif ($parameter->isDefaultValueAvailable()) {
        $args[] = $parameter->getDefaultValue();
      }
      else {
        throw new \LogicException(sprintf('Cannot autowire argument $%s of %s: no service %s.', $parameter->getName(), $class, $id));
      }
    }
    return new Command(NULL, new $class(...$args));
  }

}
