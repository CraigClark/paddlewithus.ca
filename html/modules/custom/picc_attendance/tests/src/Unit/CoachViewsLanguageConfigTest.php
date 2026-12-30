<?php

namespace Drupal\Tests\picc_attendance\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks that coaches on French pages see every registration.
 *
 * The attendance list (picc_attendance) and the roster (registration) list
 * order items joined to their session. They pick each session by its
 * original language, so a session with no French translation still shows on
 * /fr, and one with a translation gives 1 row per order item, not 2. Each
 * display renders in the page's language when a translation exists. The
 * session cards on program pages work the same way
 * (VariantSessionViewConfigTest).
 */
#[Group('picc_attendance')]
class CoachViewsLanguageConfigTest extends UnitTestCase {

  /**
   * The coach views.
   */
  public static function viewProvider(): array {
    return [
      'attendance' => ['picc_attendance'],
      'roster' => ['registration'],
    ];
  }

  /**
   * Filters on the session's original language, renders in the page's.
   */
  #[DataProvider('viewProvider')]
  public function testLanguageFallback(string $view_id): void {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    $config = Yaml::decode(file_get_contents("$sync/views.view.$view_id.yml"));

    foreach ($config['display'] as $display_id => $display) {
      $options = $display['display_options'];
      // Views doesn't share rendering_language between displays.
      $this->assertSame('***LANGUAGE_language_interface***', $options['rendering_language'] ?? NULL, "$view_id display $display_id renders in its own row language");
      if ($display_id !== 'default') {
        // Other displays use the default display's filters.
        $this->assertArrayNotHasKey('filters', $options, "$view_id display $display_id has its own filters");
      }
    }

    $filters = $config['display']['default']['display_options']['filters'];
    $found = 0;
    foreach ($filters as $id => $filter) {
      // A filter on the page's language hid English-only sessions.
      $this->assertNotSame('language', $filter['plugin_id'], "$view_id filter $id limits rows by language");
      if ($filter['field'] === 'default_langcode') {
        $this->assertSame('commerce_product_variation_field_data', $filter['table']);
        $this->assertSame('commerce_product_variation', $filter['relationship']);
        $this->assertSame('boolean', $filter['plugin_id']);
        $this->assertSame('=', $filter['operator']);
        $this->assertSame('1', (string) $filter['value']);
        $this->assertFalse($filter['exposed']);
        $found++;
      }
    }
    // Without it, a translated session gives 2 rows per order item.
    $this->assertSame(1, $found, "$view_id needs 1 default_langcode filter on the session");
  }

}
