<?php

declare(strict_types=1);

namespace Drupal\versionlock\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\versionlock\Requirements;

/**
 * Hooks for Drupal 11.2 and later. Older versions use versionlock.install.
 */
final class VersionlockHooks {

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    return Requirements::runtime();
  }

}
