<?php

namespace Drupal\Tests\daisyui_ext\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks a jump to a heading lands below the admin toolbar.
 */
#[Group('daisyui_ext')]
class AnchorScrollCssTest extends UnitTestCase {

  /**
   * Heading and section anchors get the toolbar offset on every screen.
   */
  public function testScrollMargin(): void {
    $css = file_get_contents(dirname(__DIR__, 3) . '/dist/css/app.css');
    $this->assertMatchesRegularExpression('/\.picc-site :is\(h2\[id\],\s?section\[id\]\)\{scroll-margin-top:calc\(1rem \+ var\(--drupal-displace-offset-top,\s?0px\)\)\}/', $css);
    // Not inside a media query: phones get it too.
    preg_match_all('/@media[^{]*\{(?:[^{}]*\{[^}]*\})*[^{}]*\}/', $css, $queries);
    foreach ($queries[0] as $query) {
      $this->assertStringNotContainsString('--drupal-displace-offset-top', $query);
    }
  }

}
