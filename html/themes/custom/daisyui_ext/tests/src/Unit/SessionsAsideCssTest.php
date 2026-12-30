<?php

namespace Drupal\Tests\daisyui_ext\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the sessions aside on program pages has no scrollbar of its own.
 */
#[Group('daisyui_ext')]
class SessionsAsideCssTest extends UnitTestCase {

  /**
   * The aside grows with its sessions and scrolls with the page.
   *
   * It used to be sticky with a max height and its own scrollbar. Parents
   * scrolled the page and missed the sessions further down the aside.
   */
  public function testNoInnerScroll(): void {
    $css = file_get_contents(dirname(__DIR__, 3) . '/dist/css/app.css');
    preg_match_all('/\.picc-product__aside\{([^}]*)\}/', $css, $matches);
    $this->assertNotEmpty($matches[1]);
    foreach ($matches[1] as $declarations) {
      $this->assertStringNotContainsString('overflow', $declarations);
      $this->assertStringNotContainsString('max-height', $declarations);
      $this->assertStringNotContainsString('sticky', $declarations);
    }
  }

}
