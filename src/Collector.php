<?php

declare(strict_types=1);

namespace Drupal\versionlock;

use Composer\InstalledVersions;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;

/**
 * Reads what this site runs and builds a snapshot (snapshot-api.md §3.2).
 *
 * It sends composer.lock, which is complete. Without one (a site installed
 * from tarballs) it sends the installed drupal.org projects instead.
 */
class Collector {

  public const NAME = 'versionlock-drupal';
  public const MAX_FILE_BYTES = 32 * 1024 * 1024;

  public function __construct(
    protected readonly Connection $database,
    protected readonly ModuleExtensionList $modules,
    protected readonly ThemeExtensionList $themes,
    protected readonly StateInterface $state,
    protected readonly TimeInterface $time,
    protected readonly LoggerInterface $logger,
    protected readonly string $appRoot,
  ) {}

  /**
   * The snapshot body.
   *
   * @return array<string, mixed>
   *   The payload.
   */
  public function payload(): array {
    $files = $this->files();
    $has_composer_lock = (bool) array_filter($files, static fn($f) => basename($f['path']) === 'composer.lock');
    return [
      'contract' => 1,
      'scope' => 'deployed',
      'collected_at' => gmdate('Y-m-d\TH:i:s\Z', $this->time->getCurrentTime()),
      'collector' => ['name' => self::NAME, 'version' => $this->version()],
      'files' => $files,
      'packages' => $has_composer_lock ? [] : $this->installedProjects(),
      'runtime' => $this->runtime(),
      'platform' => ['product' => 'drupal', 'version' => \Drupal::VERSION],
    ];
  }

  /**
   * The project root: where composer.json and composer.lock live.
   */
  public function root(): string {
    $configured = self::settings()['root'] ?? NULL;
    if (is_string($configured) && $configured !== '') {
      return rtrim($configured, '/');
    }
    if (class_exists(InstalledVersions::class)) {
      $path = InstalledVersions::getRootPackage()['install_path'] ?? NULL;
      if (is_string($path) && ($real = realpath($path)) !== FALSE) {
        return $real;
      }
    }
    return is_file($this->appRoot . '/../composer.lock') ? (string) realpath($this->appRoot . '/..') : $this->appRoot;
  }

  /**
   * The lockfiles to send, relative to the root. composer.lock by default.
   *
   * @return list<array{path: string, content: string}>
   *   The files.
   */
  public function files(): array {
    $paths = self::settings()['files'] ?? ['composer.lock'];
    $root = $this->root();
    $out = [];
    foreach ((array) $paths as $path) {
      if (!is_string($path) || $path === '' || str_starts_with($path, '/') || in_array('..', explode('/', $path), TRUE)) {
        $this->logger->warning('Skipping lockfile path @path: it must be relative to the project root, without "..".', ['@path' => (string) $path]);
        continue;
      }
      $file = $root . '/' . $path;
      if (!is_file($file) || !is_readable($file)) {
        continue;
      }
      if (filesize($file) > self::MAX_FILE_BYTES) {
        $this->logger->warning('Skipping @path: larger than 32 MiB.', ['@path' => $path]);
        continue;
      }
      $out[] = ['path' => $path, 'content' => (string) file_get_contents($file)];
    }
    return $out;
  }

  /**
   * The drupal.org projects installed, as Packagist packages.
   *
   * @return list<array{ecosystem: string, name: string, version: string, direct: bool}>
   *   The packages.
   */
  public function installedProjects(): array {
    $projects = ['core' => \Drupal::VERSION];
    $installed = $this->modules->getAllInstalledInfo() + $this->themes->getAllInstalledInfo();
    foreach ($installed as $info) {
      $project = $info['project'] ?? NULL;
      if (!is_string($project) || $project === '' || $project === 'drupal') {
        continue;
      }
      $version = Versions::composer((string) ($info['version'] ?? ''));
      if ($version !== NULL) {
        $projects[$project] = $version;
      }
    }
    ksort($projects);
    $out = [];
    foreach ($projects as $project => $version) {
      $out[] = [
        'ecosystem' => 'Packagist',
        'name' => 'drupal/' . strtolower($project),
        'version' => $version,
        'direct' => TRUE,
      ];
    }
    return $out;
  }

  /**
   * PHP, the database and, once a web request has shown it, the web server.
   *
   * @return list<array{product: string, version: string}>
   *   The products.
   */
  public function runtime(): array {
    $out = [];
    if ($php = Versions::leading(PHP_VERSION)) {
      $out[] = ['product' => 'php', 'version' => $php];
    }
    if ($db = $this->database()) {
      $out[] = $db;
    }
    $server = $this->state->get('versionlock.web_server');
    if (is_array($server) && isset($server['product'], $server['version'])) {
      $out[] = ['product' => $server['product'], 'version' => $server['version']];
    }
    return $out;
  }

  /**
   * Remembers the web server a web request ran on.
   *
   * Cron from drush cannot see it.
   */
  public function noteWebServer(?string $software): void {
    if ($software && ($server = Versions::webServer($software)) && $this->state->get('versionlock.web_server') !== $server) {
      $this->state->set('versionlock.web_server', $server);
    }
  }

  /**
   * The database product and version.
   *
   * @return array{product: string, version: string}|null
   *   The product, or NULL when unknown.
   */
  protected function database(): ?array {
    $type = $this->database->databaseType();
    $version = Versions::leading((string) $this->database->version());
    if ($version === NULL) {
      return NULL;
    }
    $product = match ($type) {
      'mysql' => method_exists($this->database, 'isMariaDb') && $this->database->isMariaDb() ? 'mariadb' : 'mysql',
      'pgsql' => 'postgresql',
      'sqlite' => 'sqlite',
      default => NULL,
    };
    return $product ? ['product' => $product, 'version' => $version] : NULL;
  }

  /**
   * The version of this module.
   */
  protected function version(): string {
    $info = $this->modules->getExtensionInfo('versionlock');
    $version = is_string($info['version'] ?? NULL) ? $info['version'] : 'dev';
    return substr($version, 0, 32);
  }

  /**
   * The versionlock settings from settings.php.
   *
   * @return array<string, mixed>
   *   The settings.
   */
  public static function settings(): array {
    $settings = Settings::get('versionlock', []);
    return is_array($settings) ? $settings : [];
  }

}
