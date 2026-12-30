<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the banner page title fields on the page type.
 */
#[Group('picc_ext')]
class BannerFieldsConfigTest extends UnitTestCase {

  /**
   * Reads a config/sync file.
   */
  protected function config(string $name): array {
    return Yaml::decode(file_get_contents(dirname(__DIR__, 7) . "/config/sync/$name.yml"));
  }

  /**
   * Field types, translation, link settings and the image help text.
   */
  public function testFields(): void {
    $expected = [
      'field_banner' => ['boolean', FALSE],
      'field_banner_text' => ['string_long', TRUE],
      'field_banner_primary' => ['link', TRUE],
      'field_banner_secondary' => ['link', TRUE],
    ];
    foreach ($expected as $name => [$type, $translatable]) {
      $field = $this->config("field.field.node.page.$name");
      $this->assertSame($type, $field['field_type'], $name);
      $this->assertSame($translatable, $field['translatable'], $name);
      $this->assertFalse($field['required'], $name);
      if ($type === 'link') {
        // Internal and external links, link text required with a URL.
        $this->assertSame(17, $field['settings']['link_type']);
        $this->assertSame(2, $field['settings']['title']);
      }
    }
    $banner = $this->config('field.field.node.page.field_banner');
    $this->assertSame('Show a banner at the top of the page', $banner['label']);
    // No "#" tip until sections have names editors can see.
    $this->assertStringNotContainsString('#', $this->config('field.field.node.page.field_banner_primary')['description']);
    $image = $this->config('field.field.node.page.field_page_primary_image');
    $this->assertFalse($image['translatable']);
    $this->assertStringContainsString('banner', $image['description']);
  }

  /**
   * Widgets and the conditional fields on the page form.
   */
  public function testForm(): void {
    $form = $this->config('core.entity_form_display.node.page.default')['content'];
    $this->assertSame('boolean_checkbox', $form['field_banner']['type']);
    $this->assertSame('string_textarea', $form['field_banner_text']['type']);
    $this->assertSame(3, $form['field_banner_text']['settings']['rows']);
    $this->assertSame('linkit', $form['field_banner_primary']['type']);
    $this->assertSame('linkit', $form['field_banner_secondary']['type']);

    // Text and buttons show when the box is checked. The image always
    // shows (it's every page's share image) and is required when checked.
    $states = ['field_banner_text' => 'visible', 'field_banner_primary' => 'visible', 'field_banner_secondary' => 'visible', 'field_page_primary_image' => 'required'];
    foreach ($states as $name => $state) {
      $rules = $form[$name]['third_party_settings']['conditional_fields'];
      $this->assertCount(1, $rules, $name);
      $rule = reset($rules);
      $this->assertSame('field_banner', $rule['dependee']);
      $this->assertSame($state, $rule['settings']['state']);
      $this->assertSame('checked', $rule['settings']['condition']);
      // Unchecking never wipes what was entered.
      $this->assertFalse($rule['settings']['reset']);
    }
  }

  /**
   * The fields don't print on the node, and the media library sets focal points.
   */
  public function testDisplays(): void {
    foreach (['default', 'card', 'details', 'teaser'] as $mode) {
      $display = $this->config("core.entity_view_display.node.page.$mode");
      foreach (['field_banner', 'field_banner_text', 'field_banner_primary', 'field_banner_secondary'] as $name) {
        $this->assertArrayNotHasKey($name, $display['content'], "$mode $name");
        $this->assertTrue($display['hidden'][$name], "$mode $name");
      }
    }
    $library = $this->config('core.entity_form_display.media.image.media_library');
    $this->assertSame('image_focal_point', $library['content']['field_media_image']['type']);
  }

}
