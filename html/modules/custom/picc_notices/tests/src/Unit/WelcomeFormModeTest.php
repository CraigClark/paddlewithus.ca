<?php

namespace Drupal\Tests\picc_notices\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the welcome form mode to the 4 welcome fields.
 *
 * Notice senders edit programs through this form mode without product edit
 * rights. Any field added to it would become editable by them, so adding
 * one has to be a deliberate change to this test.
 */
#[Group('picc_notices')]
class WelcomeFormModeTest extends UnitTestCase {

  /**
   * The form display has the welcome fields and nothing else.
   */
  public function testOnlyWelcomeFields(): void {
    $file = dirname(__DIR__, 7) . '/config/sync/core.entity_form_display.commerce_product.activity.welcome.yml';
    $this->assertFileExists($file);
    $display = Yaml::decode(file_get_contents($file));
    $fields = array_keys($display['content']);
    sort($fields);
    $this->assertSame(['field_welcome_body', 'field_welcome_days', 'field_welcome_enabled', 'field_welcome_subject'], $fields);
    $this->assertTrue($display['status']);
  }

}
