<?php

declare(strict_types=1);

namespace Drupal\versionlock;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;

/**
 * Decides when to send, sends, and keeps what VersionLock answered.
 *
 * It sends when the site changed (composer.lock, runtime, modules), once a
 * day regardless so VersionLock knows the site is alive, and when asked
 * (after drush deploy). A refused snapshot is not retried until something
 * changes or a day passes; a failed one is retried after the server's
 * Retry-After or an hour.
 */
class Reporter {

  public const STATE = 'versionlock.agent';
  public const DAILY = 86400 - 600;
  public const RETRY = 3600;

  public function __construct(
    protected readonly Collector $collector,
    protected readonly Client $client,
    protected readonly StateInterface $state,
    protected readonly TimeInterface $time,
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * The token from settings.php, or from the VERSIONLOCK_TOKEN variable.
   */
  public function token(): ?string {
    $token = Collector::settings()['token'] ?? getenv('VERSIONLOCK_TOKEN');
    return is_string($token) && $token !== '' ? $token : NULL;
  }

  /**
   * The API endpoint from settings.php, or the default.
   */
  public function endpoint(): string {
    $endpoint = Collector::settings()['endpoint'] ?? getenv('VERSIONLOCK_ENDPOINT');
    return is_string($endpoint) && $endpoint !== '' ? rtrim($endpoint, '/') : Client::DEFAULT_ENDPOINT;
  }

  /**
   * What the agent knows: last send, last error, last result.
   *
   * @return array<string, mixed>
   *   The status.
   */
  public function status(): array {
    return $this->state->get(self::STATE, []) + [
      'last_sent_at' => 0,
      'last_attempt_at' => 0,
      'next_attempt_at' => 0,
      'fingerprint' => NULL,
      'failed_key' => NULL,
      'snapshot_id' => NULL,
      'dirty' => FALSE,
      'error' => NULL,
      'result' => NULL,
    ];
  }

  /**
   * Cron: fetch a pending result, then send if due.
   */
  public function cron(): void {
    if ($this->token() === NULL) {
      return;
    }
    $this->refresh();
    $payload = $this->collector->payload();
    if (self::due($this->status(), self::fingerprint($payload), $this->key($payload), $this->time->getCurrentTime())) {
      $this->send($payload);
    }
  }

  /**
   * Marks the site as changed: the next cron sends.
   */
  public function markDirty(): void {
    $this->update(['dirty' => TRUE]);
  }

  /**
   * Sends now, whatever the schedule says.
   *
   * @return \Drupal\versionlock\Response|null
   *   NULL when no token is configured.
   */
  public function send(?array $payload = NULL): ?Response {
    $token = $this->token();
    if ($token === NULL) {
      return NULL;
    }
    $payload ??= $this->collector->payload();
    $now = $this->time->getCurrentTime();
    $response = $this->client->send($this->endpoint(), $token, $payload, $this->userAgent($payload));
    if ($response->ok()) {
      $this->update([
        'last_sent_at' => $now,
        'last_attempt_at' => $now,
        'next_attempt_at' => 0,
        'fingerprint' => self::fingerprint($payload),
        'failed_key' => NULL,
        'snapshot_id' => $response->body['snapshot_id'] ?? NULL,
        'dirty' => FALSE,
        'error' => NULL,
        'result' => ['status' => 'queued'],
      ]);
      return $response;
    }
    $retry = $response->retryable() ? ($response->retryAfter ?? self::RETRY) : 86400;
    $this->update([
      'last_attempt_at' => $now,
      'next_attempt_at' => $now + $retry,
      'failed_key' => $response->retryable() ? NULL : $this->key($payload),
      'error' => ['code' => $response->errorCode, 'message' => $response->errorMessage, 'at' => $now],
    ]);
    $this->logger->error('VersionLock refused the snapshot: @code: @message', [
      '@code' => (string) $response->errorCode,
      '@message' => (string) $response->errorMessage,
    ]);
    return $response;
  }

  /**
   * Fetches the result of the last snapshot while it is pending.
   */
  public function refresh(): void {
    $status = $this->status();
    $token = $this->token();
    $pending = in_array($status['result']['status'] ?? NULL, ['queued', 'processing'], TRUE);
    if (!$pending || !$status['snapshot_id'] || $token === NULL) {
      return;
    }
    $response = $this->client->status($this->endpoint(), $token, $status['snapshot_id'], $this->userAgent([]));
    if ($response->ok() && is_array($response->body)) {
      $body = $response->body;
      $result = is_array($body['result'] ?? NULL) ? $body['result'] : [];
      $this->update(['result' => [
        'status' => $body['status'] ?? 'processing',
        'processed_at' => $result['processed_at'] ?? NULL,
        'package_count' => $result['package_count'] ?? NULL,
        'unknown_versions' => $result['unknown_versions'] ?? NULL,
        'findings' => $result['findings'] ?? NULL,
        'top' => array_slice($result['top'] ?? [], 0, 10),
        'unparsed' => $result['unparsed'] ?? [],
        'failure' => $body['failure'] ?? NULL,
      ]]);
    }
    elseif ($response->status === 404) {
      $this->update(['result' => ['status' => 'expired']]);
    }
  }

  /**
   * Whether cron should send.
   *
   * @param array<string, mixed> $status
   *   The result of self::status().
   * @param string $fingerprint
   *   The fingerprint of the payload cron would send.
   * @param string $key
   *   The fingerprint and the token together: a refusal is not repeated
   *   until one of them changes.
   * @param int $now
   *   The current time.
   */
  public static function due(array $status, string $fingerprint, string $key, int $now): bool {
    $refused = $status['failed_key'] !== NULL;
    if ($refused && $status['failed_key'] !== $key) {
      return TRUE;
    }
    if ($now < (int) $status['next_attempt_at']) {
      return FALSE;
    }
    return $status['dirty']
      || $status['fingerprint'] !== $fingerprint
      || $now - (int) $status['last_sent_at'] >= self::DAILY;
  }

  /**
   * What makes two payloads the same state.
   *
   * That is everything but the clock and the collector.
   */
  public static function fingerprint(array $payload): string {
    unset($payload['collected_at'], $payload['collector']);
    return hash('sha256', serialize($payload));
  }

  /**
   * The fingerprint and the token together.
   */
  protected function key(array $payload): string {
    return hash('sha256', self::fingerprint($payload) . "\0" . (string) $this->token());
  }

  /**
   * The User-Agent header for a payload.
   */
  protected function userAgent(array $payload): string {
    $version = $payload['collector']['version'] ?? 'dev';
    return Collector::NAME . '/' . $version . ' Drupal/' . \Drupal::VERSION;
  }

  /**
   * Merges values into the stored status.
   */
  protected function update(array $values): void {
    $this->state->set(self::STATE, $values + $this->status());
  }

}
