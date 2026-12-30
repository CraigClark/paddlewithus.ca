<?php

namespace Drupal\Tests\daisyui_ext\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the link list's short line keeps its style without a span.
 */
#[Group('daisyui_ext')]
class LinkListCssTest extends UnitTestCase {

  /**
   * The line's size and colour are on the link, the title overrides them.
   *
   * Pasting into the editor removes every span (the Full HTML paste
   * filter), so the "<strong>Title</strong><span>line</span>" span can't
   * carry the style.
   */
  public function testLineStyleOnLink(): void {
    $css = file_get_contents(dirname(__DIR__, 3) . '/dist/css/app.css');
    $this->assertMatchesRegularExpression('/\.picc-links a\{[^}]*font-size:\.95rem[^}]*\}/', $css);
    $this->assertMatchesRegularExpression('/\.picc-links a\{[^}]*color:var\(--color-stone-700\)!important[^}]*\}/', $css);
    $this->assertMatchesRegularExpression('/\.picc-links strong\{[^}]*color:var\(--color-primary\)[^}]*font-size:1\.05rem[^}]*\}/', $css);
    $this->assertDoesNotMatchRegularExpression('/\.picc-links span\{/', $css);
  }

}
