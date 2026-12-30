<?php

namespace Drupal\Tests\daisyui_ext\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the banner (.picc-hero) layout rules in the built CSS.
 */
#[Group('daisyui_ext')]
class BannerCssTest extends UnitTestCase {

  /**
   * Desktop keeps the right side of the photo clear, phones fit the fold.
   */
  public function testLayout(): void {
    $css = file_get_contents(dirname(__DIR__, 3) . '/dist/css/app.css');
    // Desktop: the wash fades out by 75%, under a narrow left text block.
    $this->assertStringContainsString('.picc-hero:after{content:"";background:linear-gradient(90deg,#0a1e0fe0,#0a1e0fd1 40%,#0a1e0f66 60%,#0a1e0f00 75%)', $css);
    $this->assertMatchesRegularExpression('/\.picc-hero__body>\*\{max-width:clamp\(22rem,\s?36vw,\s?34rem\)\}/', $css);
    // Tablets: the wash reaches further, the text block is wider there.
    $this->assertStringContainsString('#0a1e0fd1 55%,#0a1e0f66 75%,#0a1e0f00 90%', $css);
    // Phones: a 16:9 photo, smaller title and lead, so the button sits above
    // the fixed Register bar on a 390x780 screen.
    $this->assertMatchesRegularExpression('/\.picc-hero img\{[^}]*aspect-ratio:16\/9/', $css);
    $this->assertStringContainsString('.picc-hero h1{margin-bottom:.5rem;font-size:1.75rem}', $css);
    // The home hero (a Banner block) has a longer title and 2 buttons: on
    // phones they sit side by side, at least 44px tall, scoped to its block.
    $this->assertStringContainsString('#block-daisyui-ext-home-hero .picc-hero h1{font-size:1.5rem}', $css);
    $this->assertStringContainsString('#block-daisyui-ext-home-hero .picc-hero .picc-actions .btn{flex:auto;min-height:2.75rem;', $css);
    $this->assertMatchesRegularExpression('/@media ?\\(max-width:379px\\)\\{#block-daisyui-ext-home-hero .picc-hero .picc-actions .btn\\{[^}]*font-size:\\.8rem/', $css);
    // The <br> between the buttons was content. The move dropped it, so no
    // rule hides it any more.
    $this->assertStringNotContainsString('.picc-actions>br', $css);
  }

}
