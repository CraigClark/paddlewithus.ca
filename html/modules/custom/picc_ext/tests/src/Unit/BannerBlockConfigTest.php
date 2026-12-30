<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\picc_ext\HomeBannerMigrator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the Banner block type config and the home hero placement.
 */
#[Group('picc_ext')]
class BannerBlockConfigTest extends UnitTestCase {

  /**
   * Reads a config/sync file.
   */
  protected function config(string $name): array {
    return Yaml::decode(file_get_contents(dirname(__DIR__, 7) . "/config/sync/$name.yml"));
  }

  /**
   * The type, its fields, form, display, translation and permissions.
   */
  public function testBlockType(): void {
    $this->assertSame('Banner', $this->config('block_content.type.banner')['label']);
    $fields = [
      'field_banner_eyebrow' => ['string', FALSE, TRUE],
      'field_banner_title' => ['string', TRUE, TRUE],
      'field_banner_text' => ['string_long', FALSE, TRUE],
      'field_banner_image' => ['entity_reference', TRUE, FALSE],
      'field_banner_primary' => ['link', FALSE, TRUE],
      'field_banner_secondary' => ['link', FALSE, TRUE],
    ];
    $form = $this->config('core.entity_form_display.block_content.banner.default');
    $view = $this->config('core.entity_view_display.block_content.banner.default');
    foreach ($fields as $name => [$type, $required, $translatable]) {
      $field = $this->config("field.field.block_content.banner.$name");
      $this->assertSame($type, $field['field_type'], $name);
      $this->assertSame($required, $field['required'], $name);
      $this->assertSame($translatable, $field['translatable'], $name);
      $this->assertNotSame('', $field['description'], $name);
      $this->assertSame('block_content', $this->config("field.storage.block_content.$name")['entity_type']);
      $this->assertArrayHasKey($name, $form['content'], $name);
      // The theme renders the block through the banner component.
      $this->assertTrue($view['hidden'][$name] ?? FALSE, $name);
    }
    $this->assertSame(['image' => 'image'], $this->config('field.field.block_content.banner.field_banner_image')['settings']['handler_settings']['target_bundles']);
    $this->assertSame('media_library_widget', $form['content']['field_banner_image']['type']);
    $this->assertSame('linkit', $form['content']['field_banner_primary']['type']);
    $this->assertSame('linkit', $form['content']['field_banner_secondary']['type']);
    foreach (['field.field.block_content.banner.field_banner_primary', 'field.field.block_content.banner.field_banner_secondary'] as $name) {
      $this->assertSame(['title' => 2, 'link_type' => 17], $this->config($name)['settings']);
    }
    $this->assertTrue($this->config('language.content_settings.block_content.banner')['third_party_settings']['content_translation']['enabled']);
    $permissions = $this->config('user.role.content_editor')['permissions'];
    foreach (['edit any banner block content', 'revert any banner block content revisions', 'view any banner block content history'] as $permission) {
      $this->assertContains($permission, $permissions);
    }
  }

  /**
   * The home hero placement shows the Banner block the move creates.
   */
  public function testPlacement(): void {
    $placement = $this->config('block.block.' . HomeBannerMigrator::PLACEMENT);
    $this->assertSame('block_content:' . HomeBannerMigrator::UUID, $placement['plugin']);
    $this->assertSame('block_content:' . HomeBannerMigrator::UUID, $placement['settings']['id']);
    $this->assertSame(['block_content:banner:' . HomeBannerMigrator::UUID], $placement['dependencies']['content']);
    $this->assertSame('<front>', $placement['visibility']['request_path']['pages']);
  }

}
