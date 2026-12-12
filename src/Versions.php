<?php

declare(strict_types=1);

namespace Drupal\versionlock;

/**
 * Version strings as VersionLock wants them (snapshot-api.md §5).
 */
final class Versions {

  /**
   * A drupal.org release version as Composer writes it.
   *
   * Drupal.org's legacy "8.x-1.15" is Composer's "1.15.0"; a semantic version
   * is already the same in both.
   *
   * @return string|null
   *   NULL for a version that names no release, such as an empty string.
   */
  public static function composer(string $version): ?string {
    $version = trim($version);
    if ($version === '' || $version === 'VERSION') {
      return NULL;
    }
    // 8.x-1.15, 7.x-2.0-beta3: drop the core prefix.
    $version = preg_replace('/^\d+\.x-/', '', $version);
    // 1.15, 1.0-beta3: legacy two-part versions get a patch number.
    if (preg_match('/^(\d+)\.(\d+)(-.+)?$/', $version, $m) && !str_ends_with($version, '.x-dev')) {
      return $m[1] . '.' . $m[2] . '.0' . ($m[3] ?? '');
    }
    return $version;
  }

  /**
   * The leading x.y.z of a version string, or NULL.
   *
   * "8.3.14-1+ubuntu24.04.1" is 8.3.14; "11.4.4-MariaDB-log" is 11.4.4.
   */
  public static function leading(string $version): ?string {
    return preg_match('/^v?(\d+\.\d+(?:\.\d+)?)/', trim($version), $m) ? $m[1] : NULL;
  }

  /**
   * A web server's endoflife.date product and version, from SERVER_SOFTWARE.
   *
   * @return array{product: string, version: string}|null
   *   NULL when the header hides the version (ServerTokens Prod).
   */
  public static function webServer(string $software): ?array {
    if (!preg_match('/^([A-Za-z][A-Za-z0-9-]*)\/(\d+(?:\.\d+){1,2})/', trim($software), $m)) {
      return NULL;
    }
    $products = [
      'apache' => 'apache-http-server',
      'nginx' => 'nginx',
      'openresty' => 'openresty',
      'litespeed' => 'litespeed',
      'caddy' => 'caddy',
      'microsoft-iis' => 'iis',
    ];
    $name = strtolower($m[1]);
    return ['product' => $products[$name] ?? $name, 'version' => $m[2]];
  }

}
