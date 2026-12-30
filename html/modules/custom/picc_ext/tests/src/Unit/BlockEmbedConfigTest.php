<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks content editors have the Embed Block button on Full HTML.
 */
#[Group('picc_ext')]
class BlockEmbedConfigTest extends UnitTestCase {

  /**
   * The button is on the toolbar, its filter runs, editors may use it.
   */
  public function testButton(): void {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    $editor = Yaml::decode(file_get_contents("$sync/editor.editor.full_html.yml"));
    $this->assertContains('ck5BlockEmbed__default', $editor['settings']['toolbar']['items']);
    $format = Yaml::decode(file_get_contents("$sync/filter.format.full_html.yml"));
    $this->assertTrue($format['filters']['ck5_block_embed']['status']);
    $role = Yaml::decode(file_get_contents("$sync/user.role.content_editor.yml"));
    $this->assertContains('use ck5 block embed button', $role['permissions']);
    $this->assertContains('use text format full_html', $role['permissions']);
  }

}
