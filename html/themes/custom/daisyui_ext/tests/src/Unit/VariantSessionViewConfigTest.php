<?php

namespace Drupal\Tests\daisyui_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks that French program pages list sessions without a translation.
 *
 * The variant_session view (the session cards on program pages) picks each
 * session and program by its original language, so a session with no French
 * translation still shows on /fr, and one with a translation shows once. It
 * renders each row in the page's language when a translation exists.
 */
#[Group('daisyui_ext')]
class VariantSessionViewConfigTest extends UnitTestCase {

  /**
   * Filters on the original language, renders in the interface language.
   */
  public function testLanguageFallback(): void {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    $config = Yaml::decode(file_get_contents("$sync/views.view.variant_session.yml"));
    $options = $config['display']['default']['display_options'];

    // Views doesn't share rendering_language between displays: each display
    // keeps its own, so every display sets it.
    foreach ($config['display'] as $display_id => $display) {
      $this->assertSame('***LANGUAGE_language_interface***', $display['display_options']['rendering_language'] ?? NULL, "Display $display_id renders in its own row language");
    }

    $tables = [];
    foreach ($options['filters'] as $id => $filter) {
      // No filter may limit rows to the page's language: that hid sessions
      // with no French translation.
      $this->assertNotSame('language', $filter['plugin_id'], "Filter $id limits rows by language");
      if ($filter['field'] === 'default_langcode') {
        $this->assertSame('boolean', $filter['plugin_id']);
        $this->assertSame('=', $filter['operator']);
        $this->assertSame('1', (string) $filter['value']);
        $this->assertFalse($filter['exposed']);
        $tables[] = $filter['table'];
      }
    }
    // 1 row per session: its original language, and its program's.
    sort($tables);
    $this->assertSame(['commerce_product_field_data', 'commerce_product_variation_field_data'], $tables);

    // The block display uses the default display's filters.
    $this->assertArrayNotHasKey('filters', $config['display']['block_session']['display_options']);
  }

}
