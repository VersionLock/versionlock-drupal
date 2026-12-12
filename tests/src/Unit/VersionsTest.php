<?php

declare(strict_types=1);

namespace Drupal\Tests\versionlock\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\versionlock\Versions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Version strings as VersionLock expects them.
 */
#[CoversClass(Versions::class)]
#[Group('versionlock')]
final class VersionsTest extends UnitTestCase {

  /**
   * Tests conversion of drupal.org versions.
   */
  public function testDrupalOrgVersionsBecomeComposerVersions(): void {
    $cases = [
      '8.x-1.15' => '1.15.0',
      '8.x-1.0-beta2' => '1.0.0-beta2',
      '7.x-2.4' => '2.4.0',
      '2.1.3' => '2.1.3',
      '6.2.0-rc1' => '6.2.0-rc1',
      '8.x-1.x-dev' => '1.x-dev',
      '2.0.x-dev' => '2.0.x-dev',
      '' => NULL,
      'VERSION' => NULL,
    ];
    foreach ($cases as $in => $want) {
      $this->assertSame($want, Versions::composer((string) $in), "composer('$in')");
    }
  }

  /**
   * Tests extracting the leading version.
   */
  public function testLeadingVersions(): void {
    $this->assertSame('8.3.14', Versions::leading('8.3.14-1+ubuntu24.04.1'));
    $this->assertSame('11.4.4', Versions::leading('11.4.4-MariaDB-log'));
    $this->assertSame('16.4', Versions::leading('16.4 (Debian 16.4-1.pgdg120+1)'));
    $this->assertNull(Versions::leading('unknown'));
  }

  /**
   * Tests parsing web server software strings.
   */
  public function testWebServers(): void {
    $this->assertSame(['product' => 'nginx', 'version' => '1.26.0'], Versions::webServer('nginx/1.26.0'));
    $this->assertSame(['product' => 'apache-http-server', 'version' => '2.4.62'], Versions::webServer('Apache/2.4.62 (Debian)'));
    $this->assertSame(['product' => 'iis', 'version' => '10.0'], Versions::webServer('Microsoft-IIS/10.0'));
    $this->assertNull(Versions::webServer('Apache'));
    $this->assertNull(Versions::webServer(''));
  }

}
