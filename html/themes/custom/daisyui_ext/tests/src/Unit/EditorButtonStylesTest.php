<?php

namespace Drupal\Tests\daisyui_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the editor's "Button" styles on links and the button row CSS.
 */
#[Group('daisyui_ext')]
class EditorButtonStylesTest extends UnitTestCase {

  /**
   * Full HTML has the Style list with the 2 button styles.
   */
  public function testStyles(): void {
    $root = dirname(__DIR__, 7);
    $editor = Yaml::decode(file_get_contents("$root/config/sync/editor.editor.full_html.yml"));
    $items = $editor['settings']['toolbar']['items'];
    $this->assertContains('style', $items);
    // Next to Link: both styles are for links.
    $this->assertSame(array_search('link', $items, TRUE) + 1, array_search('style', $items, TRUE));
    $this->assertSame([
      ['label' => 'Button', 'element' => '<a class="btn btn-primary">'],
      ['label' => 'Button (outline)', 'element' => '<a class="btn btn-outline btn-primary">'],
    ], $editor['settings']['plugins']['ckeditor5_style']['styles']);

    // 2 buttons in 1 paragraph get a gap without a picc-actions wrapper.
    $css = file_get_contents("$root/html/themes/custom/daisyui_ext/dist/css/app.css");
    $this->assertStringContainsString('.field--name-body p>a.btn+a.btn', $css);
    // Filled and outline look different in the editor too, outside any
    // CSS layer so the admin theme's link rules don't win.
    $this->assertMatchesRegularExpression('/:is\(\.ck-content,\s?\.ck-style-grid__button__preview\) a\.btn-primary:not\(\.btn-outline\)\{background-color:var\(--color-primary\)/', $css);
    $this->assertStringNotContainsString('@layer components{:is(.ck-content', $css);
    // The front end's required mark stays off admin pages (Gin has its own).
    $this->assertStringContainsString('.picc-site .form-required:after{content:"❗"', $css);
  }

}
