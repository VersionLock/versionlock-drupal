<?php

declare(strict_types=1);

namespace Drupal\Tests\versionlock\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\versionlock\Reporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * When the agent sends.
 */
#[CoversClass(Reporter::class)]
#[Group('versionlock')]
final class ReporterTest extends UnitTestCase {

  private const NOW = 1_800_000_000;

  /**
   * Builds a status array with overrides.
   */
  private static function given(array $overrides = []): array {
    return $overrides + [
      'last_sent_at' => self::NOW - 3600,
      'last_attempt_at' => self::NOW - 3600,
      'next_attempt_at' => 0,
      'fingerprint' => 'same',
      'failed_key' => NULL,
      'snapshot_id' => 'x',
      'dirty' => FALSE,
      'error' => NULL,
      'result' => NULL,
    ];
  }

  /**
   * Tests that nothing changed and a recent send waits.
   */
  public function testNothingChangedAndSentRecentlyWaits(): void {
    $this->assertFalse(Reporter::due(self::given(), 'same', 'k', self::NOW));
  }

  /**
   * Tests that a change, a day or a module install sends.
   */
  public function testChangeOrDayOrModuleInstallSends(): void {
    $this->assertTrue(Reporter::due(self::given(), 'changed', 'k', self::NOW));
    $this->assertTrue(Reporter::due(self::given(['last_sent_at' => self::NOW - 86400]), 'same', 'k', self::NOW));
    $this->assertTrue(Reporter::due(self::given(['dirty' => TRUE]), 'same', 'k', self::NOW));
    $this->assertTrue(Reporter::due(self::given(['last_sent_at' => 0, 'fingerprint' => NULL]), 'same', 'k', self::NOW));
  }

  /**
   * Tests that a failure waits for its retry time.
   */
  public function testFailureWaitsForItsRetryTime(): void {
    $status = self::given(['next_attempt_at' => self::NOW + 60, 'dirty' => TRUE]);
    $this->assertFalse(Reporter::due($status, 'changed', 'k', self::NOW));
    $this->assertTrue(Reporter::due($status, 'changed', 'k', self::NOW + 60));
  }

  /**
   * Tests that a refusal is retried only once something changes.
   */
  public function testRefusalIsRetriedOnlyOnceSomethingChanges(): void {
    $status = self::given(['failed_key' => 'refused', 'next_attempt_at' => self::NOW + 86400, 'fingerprint' => 'old']);
    $this->assertFalse(Reporter::due($status, 'new', 'refused', self::NOW));
    // A new token or a new state is a new key.
    $this->assertTrue(Reporter::due($status, 'new', 'other', self::NOW));
  }

  /**
   * Tests that the fingerprint ignores the clock and the collector.
   */
  public function testTheFingerprintIgnoresTheClockAndTheCollector(): void {
    $a = ['contract' => 1, 'collected_at' => '2026-01-01T00:00:00Z', 'collector' => ['version' => '1'], 'files' => []];
    $b = ['collected_at' => '2026-06-01T00:00:00Z', 'collector' => ['version' => '2']] + $a;
    $this->assertSame(Reporter::fingerprint($a), Reporter::fingerprint($b));
    $this->assertNotSame(Reporter::fingerprint($a), Reporter::fingerprint(['files' => [['path' => 'composer.lock']]] + $a));
  }

}
