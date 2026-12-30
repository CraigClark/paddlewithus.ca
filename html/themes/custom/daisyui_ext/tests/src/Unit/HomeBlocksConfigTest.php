<?php

namespace Drupal\Tests\daisyui_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the order of the home page sections.
 */
#[Group('daisyui_ext')]
class HomeBlocksConfigTest extends UnitTestCase {

  /**
   * The home page blocks sit in the content region in this order.
   */
  public function testOrder(): void {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    $expected = [
      'daisyui_ext_home_hero',
      'daisyui_ext_home_registration_strip',
      'daisyui_ext_home_program_path',
      // "What's happening" feed (the main content block).
      'daisyui_ext_content',
      'daisyui_ext_home_why_families',
      'daisyui_ext_home_not_racing',
      'daisyui_ext_home_thank_you',
      'daisyui_ext_home_newsletter',
    ];
    $weights = [];
    foreach ($expected as $id) {
      $block = Yaml::decode(file_get_contents("$sync/block.block.$id.yml"));
      $this->assertSame('daisyui_ext', $block['theme'], $id);
      $this->assertSame('content', $block['region'], $id);
      $this->assertTrue($block['status'], "$id is disabled");
      if ($id !== 'daisyui_ext_content') {
        $this->assertSame('<front>', $block['visibility']['request_path']['pages'], "$id isn't limited to the home page");
        $this->assertFalse($block['visibility']['request_path']['negate'], $id);
      }
      $weights[$id] = $block['weight'];
    }
    $sorted = $weights;
    asort($sorted);
    $this->assertSame($expected, array_keys($sorted));
    $this->assertSame(count($weights), count(array_unique($weights)), 'Home blocks share a weight');

    // "Why families choose us" is block_content 17.
    $block = Yaml::decode(file_get_contents("$sync/block.block.daisyui_ext_home_why_families.yml"));
    $this->assertSame('block_content:16e44194-8681-4df3-8e37-26187be5fe01', $block['plugin']);
    $this->assertSame('0', (string) $block['settings']['label_display']);
  }

}
