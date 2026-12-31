<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the heading ids filter and the "On this page" box config.
 */
#[Group('picc_ext')]
class HeadingAnchorsConfigTest extends UnitTestCase {

  /**
   * Reads a config/sync file.
   */
  protected function config(string $name): array {
    return Yaml::decode(file_get_contents(dirname(__DIR__, 7) . "/config/sync/$name.yml"));
  }

  /**
   * The text formats with body text.
   */
  public static function formats(): array {
    return [['full_html'], ['basic_html']];
  }

  /**
   * The filter runs after "Limit allowed HTML" and before the embeds.
   */
  #[DataProvider('formats')]
  public function testFilterOrder(string $format): void {
    $config = $this->config("filter.format.$format");
    $this->assertContains('picc_ext', $config['dependencies']['module']);
    $filters = $config['filters'];
    $this->assertTrue($filters['picc_heading_ids']['status']);
    $weight = $filters['picc_heading_ids']['weight'];
    // An id added before filter_html would be stripped where it's on.
    $this->assertLessThan($weight, $filters['filter_html']['weight']);
    foreach (['filter_htmlcorrector', 'ck5_block_embed', 'entity_embed', 'media_embed'] as $later) {
      if (isset($filters[$later])) {
        $this->assertGreaterThan($weight, $filters[$later]['weight'], $later);
      }
    }
  }

  /**
   * The box is on the page form, the same in every language, never shown.
   */
  public function testShowTocField(): void {
    $storage = $this->config('field.storage.node.field_show_toc');
    $this->assertSame('boolean', $storage['type']);
    $field = $this->config('field.field.node.page.field_show_toc');
    $this->assertSame("Show 'On this page' list", $field['label']);
    $this->assertFalse($field['translatable']);
    $this->assertStringContainsString('Renaming a heading changes its link, so check any button that points to it.', $field['description']);
    $form = $this->config('core.entity_form_display.node.page.default')['content'];
    $this->assertSame('boolean_checkbox', $form['field_show_toc']['type']);
    // Right under the body, with nothing else at its weight.
    $this->assertSame($form['body']['weight'] + 1, $form['field_show_toc']['weight']);
    $this->assertCount(1, array_filter($form, fn($c) => $c['weight'] === $form['field_show_toc']['weight']));
    foreach (['default', 'card', 'details', 'teaser'] as $mode) {
      $this->assertTrue($this->config("core.entity_view_display.node.page.$mode")['hidden']['field_show_toc'], $mode);
    }
  }

}
