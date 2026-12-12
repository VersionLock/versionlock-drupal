<?php

declare(strict_types=1);

namespace Drupal\versionlock;

/**
 * One answer from the VersionLock API.
 */
final class Response {

  public function __construct(
    public readonly int $status,
    public readonly ?array $body,
    public readonly ?string $errorCode,
    public readonly ?string $errorMessage,
    public readonly ?int $retryAfter,
  ) {}

  /**
   * Whether the request succeeded.
   */
  public function ok(): bool {
    return $this->errorCode === NULL;
  }

  /**
   * Whether sending the same thing again later may succeed.
   *
   * That is a network failure, 429 or 5xx (snapshot-api.md §1.2).
   */
  public function retryable(): bool {
    return $this->status === 0 || $this->status === 429 || $this->status >= 500;
  }

}
