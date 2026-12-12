<?php

declare(strict_types=1);

namespace Drupal\scolta\Console;

use Drupal\Component\Serialization\Yaml;

/**
 * The structured output formats Scolta's report commands offer.
 *
 * Scolta's own rather than core's Drupal\Core\Command\OutputFormat, which is
 * newer than this module's core floor.
 *
 * @internal
 */
enum OutputFormat: string {

  case Yaml = 'yaml';
  case Json = 'json';

  /**
   * Encodes a report in this format.
   */
  public function encode(array $data): string {
    return match ($this) {
      self::Yaml => rtrim(Yaml::encode($data), "\n"),
      self::Json => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    };
  }

}
