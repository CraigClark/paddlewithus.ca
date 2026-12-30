<?php

namespace Drupal\Tests\picc_notices\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks which roles can email families.
 *
 * Content editors and coach managers send notices as well as the Notice
 * sender role. Plain coaches don't, so a coach can't email every family in a
 * program.
 */
#[Group('picc_notices')]
class NoticeSenderRolesConfigTest extends UnitTestCase {

  /**
   * Each role and whether it may send notices.
   */
  public static function roleProvider(): array {
    return [
      'notice sender' => ['notice_sender', TRUE],
      'content editor' => ['content_editor', TRUE],
      'coach manager' => ['coach_manager', TRUE],
      'coach' => ['coach', FALSE],
    ];
  }

  /**
   * The role has the send permission only when it should.
   */
  #[DataProvider('roleProvider')]
  public function testSendPermission(string $role, bool $can_send): void {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    $config = Yaml::decode(file_get_contents("$sync/user.role.$role.yml"));
    $permissions = $config['permissions'] ?? [];

    $this->assertSame($can_send, in_array('send program notices', $permissions, TRUE), "$role can send program notices");
    $this->assertNotContains('administer picc notices', $permissions, "$role can change the notice sending settings");
    if ($can_send) {
      $this->assertContains('picc_notices', $config['dependencies']['module'], "$role depends on picc_notices");
    }
  }

}
