<?php

namespace Drupal\Tests\daisyui_ext\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the front-end dialog rules stay off admin pages.
 */
#[Group('daisyui_ext')]
class DialogScopeCssTest extends UnitTestCase {

  /**
   * Every whole-dialog scroll and backdrop rule needs body.picc-site.
   *
   * The editor loads app.css on admin pages too. Unscoped, these rules made
   * the media library dialog scroll as one block and pushed its "Insert
   * selected" button below the fold.
   */
  public function testScoped(): void {
    $css = file_get_contents(dirname(__DIR__, 3) . '/dist/css/app.css');
    preg_match_all('/([^{}]*\.ui-dialog:not\(\.ui-dialog-off-canvas\)[^{]*)\{/', $css, $matches);
    $this->assertNotEmpty($matches[1]);
    foreach ($matches[1] as $selector) {
      $this->assertStringContainsString('.picc-site', $selector, $selector);
    }
  }

}
