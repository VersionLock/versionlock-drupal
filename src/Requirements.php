<?php

declare(strict_types=1);

namespace Drupal\versionlock;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * The VersionLock line on the status report.
 */
final class Requirements {

  // REQUIREMENT_* values, for Drupal before 11.2.
  private const INFO = -1;
  private const OK = 0;
  private const WARNING = 1;
  private const ERROR = 2;

  /**
   * A severity as this Drupal wants it: the enum from 11.2, an integer before.
   */
  private static function severity(int $level): mixed {
    $enum = 'Drupal\\Core\\Extension\\Requirement\\RequirementSeverity';
    if (!enum_exists($enum)) {
      return $level;
    }
    return match ($level) {
      self::INFO => $enum::Info,
      self::OK => $enum::OK,
      self::WARNING => $enum::Warning,
      default => $enum::Error,
    };
  }

  /**
   * Builds the runtime requirement.
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  public static function runtime(): array {
    $reporter = \Drupal::service(Reporter::class);
    // One request, and only while a result is pending.
    $reporter->refresh();
    $status = $reporter->status();
    $link = Url::fromRoute('versionlock.report')->toString();
    $requirement = ['title' => new TranslatableMarkup('VersionLock')];

    if ($reporter->token() === NULL) {
      return ['versionlock' => $requirement + [
        'value' => new TranslatableMarkup('Not configured'),
        'description' => new TranslatableMarkup('Add the site token to settings.php as <code>@setting</code>.', ['@setting' => '$settings[\'versionlock\'][\'token\']']),
        'severity' => self::severity(self::WARNING),
      ]];
    }
    if ($status['error'] !== NULL && $status['last_attempt_at'] > $status['last_sent_at']) {
      return ['versionlock' => $requirement + [
        'value' => new TranslatableMarkup('Last report failed: @code', ['@code' => $status['error']['code']]),
        'description' => new TranslatableMarkup('@message <a href=":link">Details</a>.', [
          '@message' => $status['error']['message'],
          ':link' => $link,
        ]),
        'severity' => self::severity($status['error']['code'] === 'unauthorized' ? self::ERROR : self::WARNING),
      ]];
    }
    if (!$status['last_sent_at']) {
      return ['versionlock' => $requirement + [
        'value' => new TranslatableMarkup('Nothing sent yet: the next cron run sends.'),
        'severity' => self::severity(self::INFO),
      ]];
    }
    $findings = $status['result']['findings'] ?? NULL;
    if (!is_array($findings)) {
      return ['versionlock' => $requirement + [
        'value' => new TranslatableMarkup('Sent; waiting for the result.'),
        'severity' => self::severity(self::INFO),
      ]];
    }
    $serious = (int) ($findings['critical'] ?? 0) + (int) ($findings['high'] ?? 0);
    return ['versionlock' => $requirement + [
      'value' => new TranslatableMarkup('@critical critical, @high high, @medium medium, @low low', [
        '@critical' => (int) ($findings['critical'] ?? 0),
        '@high' => (int) ($findings['high'] ?? 0),
        '@medium' => (int) ($findings['medium'] ?? 0),
        '@low' => (int) ($findings['low'] ?? 0),
      ]),
      'description' => new TranslatableMarkup('Open vulnerabilities VersionLock found in this site. <a href=":link">See them</a>.', [':link' => $link]),
      'severity' => self::severity($serious > 0 ? self::ERROR : self::OK),
    ]];
  }

}
