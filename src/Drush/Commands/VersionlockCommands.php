<?php

declare(strict_types=1);

namespace Drupal\versionlock\Drush\Commands;

use Consolidation\AnnotatedCommand\CommandData;
use Consolidation\AnnotatedCommand\Hooks\HookManager;
use Drupal\versionlock\Collector;
use Drupal\versionlock\Reporter;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends to VersionLock from the command line, and after every drush deploy.
 */
final class VersionlockCommands extends DrushCommands {

  public function __construct(
    private readonly Reporter $reporter,
    private readonly Collector $collector,
  ) {
    parent::__construct();
  }

  /**
   * Creates the commands from the container.
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get(Reporter::class), $container->get(Collector::class));
  }

  /**
   * Sends a snapshot now and, with --wait, prints what VersionLock found.
   */
  #[CLI\Command(name: 'versionlock:send')]
  #[CLI\Option(name: 'wait', description: 'Seconds to wait for the result.')]
  #[CLI\Usage(name: 'drush versionlock:send --wait=30', description: 'Send, then print the open vulnerabilities.')]
  public function send(array $options = ['wait' => 0]): int {
    $response = $this->reporter->send();
    if ($response === NULL) {
      $this->logger()->error("No token: set \$settings['versionlock']['token'] in settings.php.");
      return self::EXIT_FAILURE;
    }
    if (!$response->ok()) {
      $this->logger()->error("Not sent: {$response->errorCode}: {$response->errorMessage}");
      return self::EXIT_FAILURE;
    }
    $this->logger()->success('Sent snapshot ' . ($response->body['snapshot_id'] ?? '?') . '.');
    $deadline = time() + (int) $options['wait'];
    while ((int) $options['wait'] > 0) {
      $this->reporter->refresh();
      $result = $this->reporter->status()['result'] ?? [];
      if (!in_array($result['status'] ?? NULL, ['queued', 'processing'], TRUE) || time() >= $deadline) {
        break;
      }
      sleep(2);
    }
    if ((int) $options['wait'] > 0) {
      $this->printResult();
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Prints the last result VersionLock gave.
   */
  #[CLI\Command(name: 'versionlock:status')]
  public function status(): void {
    $this->reporter->refresh();
    $this->printResult();
  }

  /**
   * Prints the snapshot this site would send, file contents shortened.
   */
  #[CLI\Command(name: 'versionlock:payload')]
  public function payload(): void {
    $payload = $this->collector->payload();
    foreach ($payload['files'] as &$file) {
      $file['content'] = strlen($file['content']) . ' bytes';
    }
    $this->output()->writeln(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
  }

  /**
   * After drush deploy, report what was deployed.
   */
  #[CLI\Hook(type: HookManager::POST_COMMAND_HOOK, target: 'deploy')]
  public function afterDeploy($result, CommandData $commandData): void {
    if ($this->reporter->token() !== NULL) {
      $response = $this->reporter->send();
      if ($response !== NULL && !$response->ok()) {
        $this->logger()->warning("VersionLock: not sent: {$response->errorCode}: {$response->errorMessage}");
      }
    }
  }

  /**
   * Prints the last result.
   */
  private function printResult(): void {
    $status = $this->reporter->status();
    $result = $status['result'] ?? [];
    $this->output()->writeln('status: ' . ($result['status'] ?? 'nothing sent'));
    if (!empty($status['error'])) {
      $this->output()->writeln("last error: {$status['error']['code']}: {$status['error']['message']}");
    }
    if (!empty($result['findings'])) {
      $f = $result['findings'];
      $this->output()->writeln(sprintf('open: %d critical, %d high, %d medium, %d low, %d unknown', $f['critical'] ?? 0, $f['high'] ?? 0, $f['medium'] ?? 0, $f['low'] ?? 0, $f['unknown'] ?? 0));
      foreach ($result['top'] ?? [] as $t) {
        $this->output()->writeln(sprintf('  %-8s %-26s %s %s -> %s', $t['severity'], $t['advisory_id'], $t['name'], implode(',', $t['versions']), $t['fixed_in'] ? implode(',', $t['fixed_in']) : 'no fix'));
      }
    }
  }

}
