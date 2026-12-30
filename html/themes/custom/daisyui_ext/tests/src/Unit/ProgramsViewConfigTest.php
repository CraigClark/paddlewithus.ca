<?php

namespace Drupal\Tests\daisyui_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the programs view: language fallback and the card blocks.
 *
 * - Every display picks each program by its original language and renders
 *   it in the page's language, so French pages list programs with no
 *   French translation yet, once each.
 * - Summer camp cards: activity type 107 (Summer camp), or Mini Canoe
 *   (product 7).
 * - Sprint cards: activity type 108 (Sprint), not adult sprint.
 * - Card orders set by editors, with empty values last.
 */
#[Group('daisyui_ext')]
class ProgramsViewConfigTest extends UnitTestCase {

  /**
   * The view's config.
   */
  protected array $config;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $sync = dirname(__DIR__, 7) . '/config/sync';
    $this->config = Yaml::decode(file_get_contents("$sync/views.view.programs.yml"));
  }

  /**
   * No display hides untranslated programs, every display renders in the
   * page's language.
   */
  public function testLanguageFallback(): void {
    foreach ($this->config['display'] as $display_id => $display) {
      $options = $display['display_options'];
      // Views doesn't share rendering_language between displays.
      $this->assertSame('***LANGUAGE_language_interface***', $options['rendering_language'] ?? NULL, "Display $display_id doesn't render in the page's language");
      if (!isset($options['filters'])) {
        continue;
      }
      $found = 0;
      foreach ($options['filters'] as $id => $filter) {
        $this->assertNotSame('language', $filter['plugin_id'], "Display $display_id filter $id limits programs by language");
        if ($filter['field'] === 'default_langcode') {
          $this->assertSame('commerce_product_field_data', $filter['table']);
          $this->assertSame('boolean', $filter['plugin_id']);
          $this->assertSame('1', (string) $filter['value']);
          $this->assertFalse($filter['exposed']);
          $found++;
        }
      }
      // Without it, a translated program shows twice.
      $this->assertSame(1, $found, "Display $display_id needs 1 default_langcode filter");
    }
  }

  /**
   * Summer camp cards: type 107 or Mini Canoe.
   */
  public function testCampCards(): void {
    $options = $this->config['display']['block_camps']['display_options'];
    $filters = $options['filters'];
    $this->assertSame(['107' => 107], $filters['field_acivity_type_target_id']['value']);
    $this->assertSame('or', $filters['field_acivity_type_target_id']['operator']);
    $this->assertSame('=', $filters['product_id']['operator']);
    $this->assertSame('7', (string) $filters['product_id']['value']['value']);
    // The 2 alternatives share a group joined with OR. Everything else must
    // still match (AND).
    $group = $filters['product_id']['group'];
    $this->assertSame($group, $filters['field_acivity_type_target_id']['group']);
    $this->assertSame('OR', $options['filter_groups']['groups'][$group]);
    $this->assertSame('AND', $options['filter_groups']['operator']);
    foreach (['status', 'type', 'default_langcode'] as $id) {
      // A filter without a group is in group 1.
      $this->assertNotSame($group, $filters[$id]['group'] ?? 1, "$id is in the OR group");
    }
  }

  /**
   * Card orders: each list sorts by a number editors set, then product ID.
   *
   * The sorts put programs with no value last (picc_registration's
   * picc_empty_last sort). The term has a row per language with the same
   * weight, so DISTINCT keeps 1 row per program.
   */
  public function testSorts(): void {
    $expected = [
      // Training year: the Season term's weight (Fall, Winter, Spring,
      // Summer, All year).
      'block_sprint' => ['taxonomy_term_field_data', 'weight_empty_last', 'field_season'],
      // Groups on /program: the program type term's weight (Summer camp
      // first, then Sprint program).
      'page_1' => ['taxonomy_term_field_data', 'weight_empty_last', 'field_acivity_type'],
      // The program's Display order number.
      'block_adults' => ['commerce_product__field_display_order', 'field_display_order_empty_last', 'none'],
    ];
    foreach ($expected as $display_id => [$table, $field, $relationship]) {
      $options = $this->config['display'][$display_id]['display_options'];
      $this->assertFalse($options['defaults']['sorts'], $display_id);
      $this->assertSame($field, array_key_first($options['sorts']), $display_id);
      $this->assertSame('product_id', array_key_last($options['sorts']), $display_id);
      $sort = $options['sorts'][$field];
      $this->assertSame($table, $sort['table'], $display_id);
      $this->assertSame('picc_empty_last', $sort['plugin_id'], $display_id);
      $this->assertSame($relationship, $sort['relationship'], $display_id);
      $this->assertSame('ASC', $sort['order'], $display_id);
      if ($relationship !== 'none') {
        $this->assertFalse($options['defaults']['relationships'], $display_id);
        $this->assertSame($relationship, $options['relationships'][$relationship]['field'], $display_id);
        $this->assertFalse($options['relationships'][$relationship]['required'], "$display_id: a program without a term would disappear");
        $this->assertFalse($options['defaults']['query'], $display_id);
        $this->assertTrue($options['query']['options']['distinct'], $display_id);
      }
    }
    // /program: inside each program type group, season (training year),
    // then display order, then title.
    $page = $this->config['display']['page_1']['display_options'];
    $this->assertSame(['weight_empty_last', 'weight_empty_last_1', 'field_display_order_empty_last', 'title', 'product_id'], array_keys($page['sorts']));
    $this->assertSame('field_season', $page['sorts']['weight_empty_last_1']['relationship']);
    $this->assertSame('picc_empty_last', $page['sorts']['weight_empty_last_1']['plugin_id']);
    $this->assertSame('picc_empty_last', $page['sorts']['field_display_order_empty_last']['plugin_id']);
    $this->assertSame('commerce_product_field_data', $page['sorts']['title']['table']);
    $this->assertFalse($page['relationships']['field_season']['required']);

    // Groups on the term ID, not its rendered name, so a program that isn't
    // translated joins its French group (the theme names the group).
    $this->assertSame([['field' => 'field_acivity_type', 'rendered' => FALSE, 'rendered_strip' => FALSE]], $this->config['display']['default']['display_options']['style']['options']['grouping']);

    // The other displays keep product ID order.
    $this->assertSame(['product_id'], array_keys($this->config['display']['default']['display_options']['sorts']));
    foreach (['block_camps', 'block_card', 'block_sale'] as $display_id) {
      $this->assertArrayNotHasKey('sorts', $this->config['display'][$display_id]['display_options'], $display_id);
    }
  }

  /**
   * The order fields are on the program form and off the program page.
   */
  public function testOrderFields(): void {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    $storage = Yaml::decode(file_get_contents("$sync/field.storage.commerce_product.field_display_order.yml"));
    $this->assertSame('integer', $storage['type']);
    $field = Yaml::decode(file_get_contents("$sync/field.field.commerce_product.activity.field_display_order.yml"));
    $this->assertFalse($field['required']);
    $form = Yaml::decode(file_get_contents("$sync/core.entity_form_display.commerce_product.activity.default.yml"));
    $view = Yaml::decode(file_get_contents("$sync/core.entity_view_display.commerce_product.activity.default.yml"));
    foreach (['field_display_order', 'field_season'] as $name) {
      $this->assertArrayHasKey($name, $form['content'], "$name isn't on the program form");
      $this->assertContains($name, $form['third_party_settings']['field_group']['group_activity_info']['children']);
      $this->assertTrue($view['hidden'][$name] ?? FALSE, "$name shows on program pages");
    }
  }

  /**
   * Sprint cards: type 108, not adult, the same card style as the camps.
   */
  public function testSprintCards(): void {
    $sprint = $this->config['display']['block_sprint'] ?? NULL;
    $this->assertNotNull($sprint, 'The block_sprint display is missing');
    $this->assertSame('block', $sprint['display_plugin']);
    $options = $sprint['display_options'];
    $filters = $options['filters'];
    $this->assertSame(['108' => 108], $filters['field_acivity_type_target_id']['value']);
    $this->assertSame('list_field', $filters['field_audience_value']['plugin_id']);
    $this->assertSame('not', $filters['field_audience_value']['operator']);
    $this->assertSame(['adult' => 'adult'], $filters['field_audience_value']['value']);
    $this->assertArrayNotHasKey('product_id', $filters);
    $this->assertSame(['operator' => 'AND', 'groups' => [1 => 'AND']], $options['filter_groups']);
    // The camps' "before registration opens" message doesn't belong here.
    $this->assertArrayNotHasKey('empty', $options);
    // Same cards as the camps block.
    $camps = $this->config['display']['block_camps']['display_options'];
    $this->assertSame($camps['style'], $options['style']);
    $this->assertSame($camps['defaults']['row'], $options['defaults']['row']);
  }

}
