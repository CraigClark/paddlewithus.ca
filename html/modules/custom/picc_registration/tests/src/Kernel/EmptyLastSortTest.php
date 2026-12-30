<?php

namespace Drupal\Tests\picc_registration\Kernel;

use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductType;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\commerce\Kernel\CommerceKernelTestBase;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the "empty last" sort used by the program card blocks.
 */
#[Group('picc_registration')]
#[RunTestsInSeparateProcesses]
class EmptyLastSortTest extends CommerceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'path',
    'commerce_product',
    'commerce_stock',
    'datetime',
    'language',
    'content_translation',
    'taxonomy',
    'webform',
    'picc_registration',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('commerce_product');
    $this->installEntitySchema('commerce_product_variation');
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['commerce_product']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    ProductVariationType::create(['id' => 'activity', 'label' => 'Activity', 'orderItemType' => 'default', 'generateTitle' => FALSE])->save();
    ProductType::create(['id' => 'activity', 'label' => 'Activity', 'variationTypes' => ['activity']])->save();
    Vocabulary::create(['vid' => 'season', 'name' => 'Season'])->save();
    $this->container->get('content_translation.manager')->setEnabled('taxonomy_term', 'season', TRUE);
    FieldStorageConfig::create(['field_name' => 'field_display_order', 'entity_type' => 'commerce_product', 'type' => 'integer'])->save();
    FieldConfig::create(['field_name' => 'field_display_order', 'entity_type' => 'commerce_product', 'bundle' => 'activity', 'label' => 'Display order'])->save();
    FieldStorageConfig::create(['field_name' => 'field_season', 'entity_type' => 'commerce_product', 'type' => 'entity_reference', 'settings' => ['target_type' => 'taxonomy_term']])->save();
    FieldConfig::create(['field_name' => 'field_season', 'entity_type' => 'commerce_product', 'bundle' => 'activity', 'label' => 'Season'])->save();
    $this->container->get('views.views_data')->clear();
  }

  /**
   * Builds a product list sorted by $sorts, then product ID.
   */
  protected function resultIds(array $sorts, array $relationships = []): array {
    $sort = fn($table, $field, $rel, $plugin) => ['id' => $field, 'table' => $table, 'field' => $field, 'relationship' => $rel, 'plugin_id' => $plugin, 'order' => 'ASC'];
    $display_sorts = [];
    foreach ($sorts as [$table, $field, $rel]) {
      $display_sorts[$field] = $sort($table, $field, $rel, 'picc_empty_last');
    }
    $display_sorts['product_id'] = $sort('commerce_product_field_data', 'product_id', 'none', 'standard');
    View::create([
      'id' => 'test_empty_last',
      'base_table' => 'commerce_product_field_data',
      'display' => [
        'default' => [
          'display_plugin' => 'default',
          'id' => 'default',
          'display_options' => [
            // No access rewrite: this tests the sort, not product access.
            'query' => ['type' => 'views_query', 'options' => ['distinct' => TRUE, 'disable_sql_rewrite' => TRUE]],
            'relationships' => $relationships,
            'sorts' => $display_sorts,
            'pager' => ['type' => 'none'],
          ],
        ],
      ],
    ])->save();
    $ids = array_map(fn($row) => (int) $row->_entity->id(), Views::getViewResult('test_empty_last'));
    View::load('test_empty_last')->delete();
    return $ids;
  }

  /**
   * Creates an activity product.
   */
  protected function product(string $title, array $values = []): int {
    $product = Product::create(['type' => 'activity', 'title' => $title, 'stores' => [$this->store]] + $values);
    $product->save();
    return (int) $product->id();
  }

  /**
   * Programs with no display order go last, the rest go by number.
   */
  public function testDisplayOrder(): void {
    $none = $this->product('No number');
    $second = $this->product('Second', ['field_display_order' => 2]);
    $first = $this->product('First', ['field_display_order' => 1]);
    $zero = $this->product('Zero', ['field_display_order' => 0]);
    $this->assertSame([$zero, $first, $second, $none], $this->resultIds([
      ['commerce_product__field_display_order', 'field_display_order_empty_last', 'none'],
    ]));
  }

  /**
   * Programs with no term go last, by term weight through a relationship,
   * once each when the term is translated.
   */
  public function testTermWeight(): void {
    $fall = Term::create(['vid' => 'season', 'name' => 'Fall', 'weight' => 0]);
    $fall->save();
    $winter = Term::create(['vid' => 'season', 'name' => 'Winter', 'weight' => 1]);
    $winter->save();
    $winter->addTranslation('fr', ['name' => 'Hiver'])->save();
    // Created first, so a plain ASC sort would put it at the top.
    $none = $this->product('No season');
    $w = $this->product('Winter', ['field_season' => $winter->id()]);
    $f = $this->product('Fall', ['field_season' => $fall->id()]);
    $relationships = [
      'field_season' => ['id' => 'field_season', 'table' => 'commerce_product__field_season', 'field' => 'field_season', 'relationship' => 'none', 'plugin_id' => 'standard', 'required' => FALSE],
    ];
    $this->assertSame([$f, $w, $none], $this->resultIds([
      ['taxonomy_term_field_data', 'weight_empty_last', 'field_season'],
    ], $relationships));
  }

}
