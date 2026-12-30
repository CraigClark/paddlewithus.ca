<?php

namespace Drupal\Tests\picc_registration\Kernel;

use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductType;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\commerce\Kernel\CommerceKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests activity session titles in English and French.
 */
#[Group('picc_registration')]
#[RunTestsInSeparateProcesses]
class SessionTitleTest extends CommerceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'path',
    'commerce_product',
    'commerce_stock',
    'datetime',
    'datetime_range',
    'language',
    'locale',
    'content_translation',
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
    $this->installConfig(['commerce_product']);
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    ProductVariationType::create(['id' => 'activity', 'label' => 'Activity', 'orderItemType' => 'default', 'generateTitle' => FALSE])->save();
    ProductType::create(['id' => 'activity', 'label' => 'Activity', 'variationTypes' => ['activity']])->save();
    FieldStorageConfig::create(['field_name' => 'field_date_range', 'entity_type' => 'commerce_product_variation', 'type' => 'daterange', 'settings' => ['datetime_type' => 'date']])->save();
    FieldConfig::create(['field_name' => 'field_date_range', 'entity_type' => 'commerce_product_variation', 'bundle' => 'activity', 'label' => 'Dates', 'translatable' => FALSE])->save();
    FieldStorageConfig::create(['field_name' => 'field_desc', 'entity_type' => 'commerce_product_variation', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_desc', 'entity_type' => 'commerce_product_variation', 'bundle' => 'activity', 'label' => 'Description', 'translatable' => TRUE])->save();

    // The site gets month names from its French translations.
    $locale = $this->container->get('locale.storage');
    foreach (['June' => 'juin', 'August' => 'août', 'September' => 'septembre', 'July' => 'juillet'] as $en => $fr) {
      $source = $locale->createString(['source' => $en, 'context' => 'Long month name'])->save();
      $locale->createTranslation(['lid' => $source->lid, 'language' => 'fr', 'translation' => $fr])->save();
    }
  }

  /**
   * Saving a session in 1 language rebuilds the title in every language.
   */
  public function testSaveRebuildsEveryLanguage(): void {
    $variation = ProductVariation::create([
      'type' => 'activity',
      'sku' => 'sprint-u14',
      'title' => 'x',
      'price' => new Price('1845', 'CAD'),
      'field_desc' => 'U14',
      'field_date_range' => ['value' => '2027-06-28', 'end_value' => '2027-08-20'],
    ]);
    $variation->save();
    $product = Product::create(['type' => 'activity', 'title' => 'Summer sprint', 'stores' => [$this->store], 'variations' => [$variation]]);
    $product->save();
    $product->addTranslation('fr', ['title' => 'Sprint d’été'])->save();
    $variation = $this->reloadEntity($variation);
    $variation->addTranslation('fr', ['title' => 'x', 'field_desc' => 'U14'])->save();

    // Change the dates on the English side and save only that.
    $variation = $this->reloadEntity($variation);
    $variation->set('field_date_range', ['value' => '2027-07-05', 'end_value' => '2027-08-20']);
    $variation->save();

    $variation = $this->reloadEntity($variation);
    $this->assertSame('Summer sprint U14, July 5 to August 20, 2027', $variation->getTitle());
    $this->assertSame('Sprint d’été U14, du 5 juillet au 20 août 2027', $variation->getTranslation('fr')->getTitle());
  }

  /**
   * Date ranges for session titles and program cards, per language.
   */
  public function testDateRange(): void {
    $this->assertSame('June 28 to August 20, 2027', _picc_registration_date_range('2027-06-28', '2027-08-20', 'en'));
    $this->assertSame('du 28 juin au 20 août 2027', _picc_registration_date_range('2027-06-28', '2027-08-20', 'fr'));
    $this->assertSame('November 2, 2026 to April 24, 2027', _picc_registration_date_range('2026-11-02', '2027-04-24', 'en'));
    $this->assertSame('June 21 to 25, 2027', _picc_registration_date_range('2027-06-21', '2027-06-25', 'en'));
    $this->assertSame('du 1er au 4 juin 2027', _picc_registration_date_range('2027-06-01', '2027-06-04', 'fr'));
    $this->assertSame('le 1er juin 2027', _picc_registration_date_range('2027-06-01', '2027-06-01', 'fr'));
    $this->assertSame('June 28, 2027', _picc_registration_date_range('2027-06-28', '2027-06-28', 'en'));
  }

  /**
   * Titles name the program, the description and the dates, per language.
   */
  public function testTitles(): void {
    $variation = ProductVariation::create([
      'type' => 'activity',
      'sku' => 'sprint-u12',
      'title' => 'x',
      'price' => new Price('1820', 'CAD'),
      'field_desc' => 'U12',
      'field_date_range' => ['value' => '2027-06-28', 'end_value' => '2027-08-20'],
    ]);
    $variation->save();
    $product = Product::create(['type' => 'activity', 'title' => 'Summer sprint', 'stores' => [$this->store], 'variations' => [$variation]]);
    $product->save();
    $product->addTranslation('fr', ['title' => 'Sprint d’été'])->save();
    $variation = $this->reloadEntity($variation);
    $french = $variation->addTranslation('fr', ['title' => 'x', 'field_desc' => 'U12']);

    $this->assertSame('Summer sprint U12, June 28 to August 20, 2027', _picc_registration_session_title($variation));
    $this->assertSame('Sprint d’été U12, du 28 juin au 20 août 2027', _picc_registration_session_title($french));

    // A session that runs into the next year names both years.
    $variation->set('field_date_range', ['value' => '2026-09-07', 'end_value' => '2027-08-20']);
    $french->set('field_date_range', ['value' => '2026-09-07', 'end_value' => '2027-08-20']);
    $this->assertSame('Summer sprint U12, September 7, 2026 to August 20, 2027', _picc_registration_session_title($variation));
    $this->assertSame('Sprint d’été U12, du 7 septembre 2026 au 20 août 2027', _picc_registration_session_title($french));

    // A 1-day session gives just the date.
    $variation->set('field_date_range', ['value' => '2027-06-28', 'end_value' => '2027-06-28']);
    $french->set('field_date_range', ['value' => '2027-06-28', 'end_value' => '2027-06-28']);
    $this->assertSame('Summer sprint U12, June 28, 2027', _picc_registration_session_title($variation));
    $this->assertSame('Sprint d’été U12, le 28 juin 2027', _picc_registration_session_title($french));
    // French writes the first of the month as "1er".
    $french->set('field_date_range', ['value' => '2027-06-01', 'end_value' => '2027-08-01']);
    $this->assertSame('Sprint d’été U12, du 1er juin au 1er août 2027', _picc_registration_session_title($french));
    $french->set('field_date_range', ['value' => '2027-06-01', 'end_value' => '2027-06-01']);
    $this->assertSame('Sprint d’été U12, le 1er juin 2027', _picc_registration_session_title($french));
    $french->set('field_date_range', ['value' => '2027-06-10', 'end_value' => '2027-06-11']);
    $this->assertSame('Sprint d’été U12, du 10 au 11 juin 2027', _picc_registration_session_title($french));
    // A session inside 1 month names the month once.
    $french->set('field_date_range', ['value' => '2027-06-01', 'end_value' => '2027-06-04']);
    $this->assertSame('Sprint d’été U12, du 1er au 4 juin 2027', _picc_registration_session_title($french));
    $variation->set('field_date_range', ['value' => '2027-06-21', 'end_value' => '2027-06-25']);
    $this->assertSame('Summer sprint U12, June 21 to 25, 2027', _picc_registration_session_title($variation));
    $variation->set('field_date_range', ['value' => '2027-06-28', 'end_value' => '2027-08-20']);

    // No description: no stray space before the comma.
    $variation->set('field_desc', NULL);
    $this->assertSame('Summer sprint, June 28 to August 20, 2027', _picc_registration_session_title($variation));

    // An English-only session can be named in French on a French page.
    $this->assertSame('Sprint d’été, du 28 juin au 20 août 2027', _picc_registration_session_title($variation, 'fr'));

    // No dates: leave the title to the pattern.
    $variation->set('field_date_range', NULL);
    $this->assertNull(_picc_registration_session_title($variation));
  }

}
