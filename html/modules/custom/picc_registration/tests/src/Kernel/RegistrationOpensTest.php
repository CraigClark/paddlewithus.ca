<?php

namespace Drupal\Tests\picc_registration\Kernel;

use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductType;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\commerce\Kernel\CommerceKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the registration opening date (field_registration_opens).
 *
 * Until the date, the program page says when registration opens and the
 * handlers refuse sign-ups. At the date, cron clears the cached pages once.
 */
#[Group('picc_registration')]
#[RunTestsInSeparateProcesses]
class RegistrationOpensTest extends CommerceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'path',
    'commerce_product',
    'commerce_stock',
    'datetime',
    'language',
    'locale',
    'webform',
    'picc_registration',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The club charges in Canadian dollars.
    $this->container->get('commerce_price.currency_importer')->import('CAD');
    $this->store->setDefaultCurrencyCode('CAD')->save();
    $this->installEntitySchema('commerce_product');
    $this->installEntitySchema('commerce_product_variation');
    $this->installConfig(['commerce_product']);
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    ProductVariationType::create(['id' => 'activity', 'label' => 'Activity', 'orderItemType' => 'default', 'generateTitle' => FALSE])->save();
    ProductVariationType::create(['id' => 'swim_test_slot', 'label' => 'Swim test slot', 'orderItemType' => 'default', 'generateTitle' => FALSE])->save();
    ProductType::create(['id' => 'activity', 'label' => 'Activity', 'variationTypes' => ['activity', 'swim_test_slot']])->save();
    FieldStorageConfig::create(['field_name' => 'field_registration_opens', 'entity_type' => 'commerce_product', 'type' => 'datetime', 'settings' => ['datetime_type' => 'datetime']])->save();
    FieldConfig::create(['field_name' => 'field_registration_opens', 'entity_type' => 'commerce_product', 'bundle' => 'activity', 'label' => 'Registration opens'])->save();
  }

  /**
   * A program opening $seconds from now, or with no date.
   */
  protected function program(?int $seconds): ProductInterface {
    $values = ['type' => 'activity', 'title' => 'Camp', 'stores' => [$this->store]];
    if ($seconds !== NULL) {
      $values['field_registration_opens'] = $this->storage(time() + $seconds);
    }
    $product = Product::create($values);
    $product->save();
    return $product;
  }

  /**
   * A timestamp in the field's storage format (UTC).
   */
  protected function storage(int $timestamp): string {
    return (new DrupalDateTime('@' . $timestamp, 'UTC'))->format(DateTimeItemInterface::DATETIME_STORAGE_FORMAT);
  }

  /**
   * Only a date still to come holds registration closed.
   */
  public function testOpensAt(): void {
    $this->assertNull(_picc_registration_opens_at($this->program(NULL)), 'No date: open.');
    $this->assertNull(_picc_registration_opens_at($this->program(-60)), 'Date passed: open.');
    $future = $this->program(3600);
    $opens = _picc_registration_opens_at($future);
    $this->assertNotNull($opens, 'Date to come: closed.');
    $this->assertEqualsWithDelta(time() + 3600, $opens, 5);
  }

  /**
   * The date reads the way people write it, in Ottawa time.
   */
  public function testFormat(): void {
    // January 11, 2027 at midnight Ottawa time is 05:00 UTC.
    $timestamp = (new \DateTimeImmutable('2027-01-11 00:00:00', new \DateTimeZone('America/Toronto')))->getTimestamp();
    $this->assertSame('January 11, 2027', _picc_registration_format_opens($timestamp));
    // 1 minute before is still January 10 in Ottawa, though January 11 in UTC.
    $this->assertSame('January 10, 2027', _picc_registration_format_opens($timestamp - 60));

    ConfigurableLanguage::createFromLangcode('fr')->save();
    // The site gets month names from its French translations. Add the one
    // this date needs.
    $locale = $this->container->get('locale.storage');
    $source = $locale->createString(['source' => 'January', 'context' => 'Long month name'])->save();
    $locale->createTranslation(['lid' => $source->lid, 'language' => 'fr', 'translation' => 'janvier'])->save();
    $this->container->get('language.default')->set(ConfigurableLanguage::load('fr'));
    $this->container->get('language_manager')->reset();
    $this->assertSame('11 janvier 2027', _picc_registration_format_opens($timestamp));
  }

  /**
   * Cron clears a product's cached pages once per opening date.
   */
  public function testCronClearsOnce(): void {
    $cache = $this->container->get('cache.render');
    $opened = $this->program(-60);
    $waiting = $this->program(3600);
    $cache_item = function (ProductInterface $product) use ($cache): string {
      $cid = 'page:' . $product->id();
      $cache->set($cid, 'cached', -1, $product->getCacheTags());
      return $cid;
    };

    $opened_cid = $cache_item($opened);
    $waiting_cid = $cache_item($waiting);
    _picc_registration_clear_opened_products();
    $this->assertFalse($cache->get($opened_cid), 'The opened program\'s pages are cleared.');
    $this->assertNotFalse($cache->get($waiting_cid), 'A program still waiting keeps its pages.');
    $this->assertSame([$opened->id() => $opened->get('field_registration_opens')->value], $this->container->get('state')->get('picc_registration.opened_products'));

    // The next cron run leaves it alone.
    $opened_cid = $cache_item($opened);
    _picc_registration_clear_opened_products();
    $this->assertNotFalse($cache->get($opened_cid), 'Cleared once, not on every cron.');

    // A new opening date that has also passed clears again.
    $opened->set('field_registration_opens', $this->storage(time() - 30))->save();
    $opened_cid = $cache_item($opened);
    _picc_registration_clear_opened_products();
    $this->assertFalse($cache->get($opened_cid), 'A changed date counts as a new opening.');
  }


  /**
   * Both registration handlers refuse sign-ups until the date.
   */
  public function testHandlersRefuseBeforeTheDate(): void {
    $handlers = $this->container->get('plugin.manager.webform.handler');
    $cases = [
      'picc_registration_handler' => ['activity', 'Registration for this program opens on '],
      'picc_swim_test_registration_handler' => ['swim_test_slot', 'Swim test booking opens on '],
    ];
    foreach ($cases as $handler_id => [$bundle, $message]) {
      $handler = $handlers->createInstance($handler_id);
      $check = new \ReflectionMethod($handler, 'validateRegistrationOpen');
      foreach (['future' => 3600, 'past' => -60, 'none' => NULL] as $case => $seconds) {
        $product = $this->program($seconds);
        $variation = ProductVariation::create(['type' => $bundle, 'sku' => $this->randomMachineName(), 'title' => 'Session', 'price' => new Price('0', 'CAD')]);
        $variation->save();
        $product->addVariation($variation)->save();
        $variation = $this->reloadEntity($variation);
        try {
          $check->invoke($handler, $variation);
          $this->assertNotSame('future', $case, "$handler_id lets people register before the date.");
        }
        catch (\Exception $e) {
          $this->assertSame('future', $case, "$handler_id refused with no date to come ($case).");
          $this->assertStringStartsWith($message, $e->getMessage());
        }
      }
    }
  }

}
