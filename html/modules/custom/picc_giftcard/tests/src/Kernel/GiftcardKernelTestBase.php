<?php

namespace Drupal\Tests\picc_giftcard\Kernel;

use Drupal\commerce_giftcard\Entity\Giftcard;
use Drupal\commerce_giftcard\Entity\GiftcardInterface;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\picc_giftcard_test\RecordingMailer;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;

/**
 * Sets up gift cards the way the site has them.
 *
 * The gift card types, order item type and fields only exist in
 * config/sync, so they're imported from there. The tests run against the
 * real config, not a copy of it.
 */
abstract class GiftcardKernelTestBase extends OrderKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'file',
    'text',
    'taxonomy',
    'commerce_promotion',
    'picc_discount',
    'commerce_giftcard',
    'picc_giftcard',
    'picc_giftcard_test',
  ];

  /**
   * Config from config/sync that the gift card code relies on.
   */
  const SITE_CONFIG = [
    'commerce_giftcard.giftcard_type.standard',
    'commerce_giftcard.giftcard_type.complimentary',
    'commerce_order.commerce_order_item_type.giftcard_purchase',
    'commerce_product.commerce_product_type.giftcard',
    'commerce_product.commerce_product_variation_type.giftcard',
    'field.storage.commerce_giftcard.field_recipient_name',
    'field.storage.commerce_giftcard.field_from_name',
    'field.storage.commerce_giftcard.field_giftcard_message',
    'field.storage.commerce_giftcard.field_complimentary_reason',
    'field.storage.commerce_giftcard.field_complimentary_note',
    'field.field.commerce_giftcard.standard.field_recipient_name',
    'field.field.commerce_giftcard.standard.field_from_name',
    'field.field.commerce_giftcard.standard.field_giftcard_message',
    'field.field.commerce_giftcard.complimentary.field_recipient_name',
    'field.field.commerce_giftcard.complimentary.field_from_name',
    'field.field.commerce_giftcard.complimentary.field_giftcard_message',
    'field.field.commerce_giftcard.complimentary.field_complimentary_reason',
    'field.field.commerce_giftcard.complimentary.field_complimentary_note',
    'field.storage.commerce_order_item.field_recipient_name',
    'field.storage.commerce_order_item.field_from_name',
    'field.storage.commerce_order_item.field_giftcard_message',
    'field.field.commerce_order_item.giftcard_purchase.field_recipient_name',
    'field.field.commerce_order_item.giftcard_purchase.field_from_name',
    'field.field.commerce_order_item.giftcard_purchase.field_giftcard_message',
    'field.storage.commerce_product_variation.commerce_giftcard_amount',
    'field.storage.commerce_product_variation.commerce_giftcard_type',
    'field.field.commerce_product_variation.giftcard.commerce_giftcard_amount',
    'field.field.commerce_product_variation.giftcard.commerce_giftcard_type',
    'taxonomy.vocabulary.sale_type',
    'field.storage.taxonomy_term.field_discount_percent',
    'field.storage.taxonomy_term.field_sale_ends',
    'field.field.taxonomy_term.sale_type.field_discount_percent',
    'field.field.taxonomy_term.sale_type.field_sale_ends',
    'field.storage.commerce_product_variation.field_sale_type',
    'field.field.commerce_product_variation.giftcard.field_sale_type',
  ];

  /**
   * The customer placing orders.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $customer;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Record gift card emails instead of sending them.
    $container->register('picc_giftcard.mailer', RecordingMailer::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The club charges in Canadian dollars.
    $this->container->get('commerce_price.currency_importer')->import('CAD');
    $this->store->setDefaultCurrencyCode('CAD')->save();
    $this->installEntitySchema('file');
    $this->installEntitySchema('commerce_giftcard');
    $this->installEntitySchema('commerce_giftcard_transaction');
    $this->installSchema('file', ['file_usage']);
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('commerce_promotion');
    $this->installEntitySchema('commerce_promotion_coupon');
    $this->installSchema('commerce_promotion', ['commerce_promotion_usage']);
    $this->importSiteConfig(static::SITE_CONFIG);

    // User 1 bypasses access checks, so use it up first.
    $this->createUser();
    $this->customer = $this->createUser([], NULL, FALSE, ['mail' => 'buyer@example.com']);
  }

  /**
   * {@inheritdoc}
   */
  protected function installConfig($modules): void {
    // commerce_giftcard's admin view needs the site's default country, which
    // comes from system config. Same trick as commerce_giftcard's own tests.
    if ($modules == ['commerce_store']) {
      parent::installConfig(['system']);
    }
    parent::installConfig($modules);
  }

  /**
   * Creates config entities from the site's config/sync folder.
   */
  protected function importSiteConfig(array $names): void {
    $source = new FileStorage($this->root . '/../config/sync');
    $config_manager = $this->container->get('config.manager');
    foreach ($names as $name) {
      $data = $source->read($name);
      $this->assertNotFalse($data, "config/sync/$name.yml exists.");
      unset($data['uuid'], $data['_core']);
      $entity_type_id = $config_manager->getEntityTypeIdByName($name);
      $storage = $this->container->get('entity_type.manager')->getStorage($entity_type_id);
      $storage->createFromStorageRecord($data)->save();
    }
  }

  /**
   * Returns the recording mailer.
   */
  protected function mailer(): RecordingMailer {
    return $this->container->get('picc_giftcard.mailer');
  }

  /**
   * Creates a gift card amount for sale.
   */
  protected function createGiftcardVariation(string $price, string $type = 'standard'): ProductVariationInterface {
    $variation = ProductVariation::create([
      'type' => 'giftcard',
      'sku' => $this->randomMachineName(),
      'title' => 'Gift card',
      'price' => new Price($price, 'CAD'),
      'commerce_giftcard_type' => $type,
      'status' => TRUE,
    ]);
    $variation->save();
    Product::create([
      'type' => 'giftcard',
      'title' => 'Gift cards',
      'stores' => [$this->store],
      'variations' => [$variation],
    ])->save();
    return $this->reloadEntity($variation);
  }

  /**
   * Creates a gift card with a balance, the way an admin would.
   */
  protected function createGiftcard(string $balance, string $type = 'standard', array $values = []): GiftcardInterface {
    $giftcard = Giftcard::create($values + [
      'type' => $type,
      'code' => strtoupper($this->randomMachineName(12)),
      'balance' => new Price($balance, 'CAD'),
      'stores' => [$this->store],
    ]);
    $giftcard->save();
    return $this->reloadEntity($giftcard);
  }

  /**
   * Creates a draft order for the customer.
   *
   * @param \Drupal\commerce_order\Entity\OrderItemInterface[] $items
   *   The order items.
   * @param \Drupal\commerce_giftcard\Entity\GiftcardInterface[] $giftcards
   *   Gift cards applied to the order.
   */
  protected function createOrder(array $items, array $giftcards = []): OrderInterface {
    $order = Order::create([
      'type' => 'default',
      'store_id' => $this->store,
      'uid' => $this->customer,
      'mail' => $this->customer->getEmail(),
      'state' => 'draft',
      'order_items' => $items,
      'commerce_giftcards' => $giftcards,
    ]);
    $order->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $order->save();
    return $this->reloadEntity($order);
  }

  /**
   * Creates a program line (any order item that isn't a gift card).
   */
  protected function createProgramItem(string $price): OrderItem {
    $item = OrderItem::create([
      'type' => 'test',
      'title' => 'Paddle camp',
      'quantity' => 1,
      'unit_price' => new Price($price, 'CAD'),
    ]);
    $item->save();
    return $item;
  }

  /**
   * Creates a gift card purchase line.
   */
  protected function createGiftcardItem(ProductVariationInterface $variation, int $quantity = 1, array $values = []): OrderItem {
    $item = OrderItem::create($values + [
      'type' => 'giftcard_purchase',
      'purchased_entity' => $variation,
      'quantity' => $quantity,
      'unit_price' => $variation->getPrice(),
    ]);
    $item->save();
    return $item;
  }

  /**
   * Refreshes and saves a draft order, like the cart does.
   */
  protected function refresh(OrderInterface $order): OrderInterface {
    // Start clean, like a new page load. Loaded entities keep the entities
    // they reference in memory.
    $this->container->get('entity.memory_cache')->deleteAll();
    $order = $this->reloadEntity($order);
    $order->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $order->save();
    return $this->reloadEntity($order);
  }

  /**
   * Total of the gift card adjustments on an order, as a positive number.
   */
  protected function giftcardCoverage(OrderInterface $order): string {
    $covered = '0';
    foreach ($order->getAdjustments() as $adjustment) {
      if ($adjustment->getType() === 'commerce_giftcard') {
        $covered = bcsub($covered, $adjustment->getAmount()->getNumber(), 6);
      }
    }
    return rtrim(rtrim($covered, '0'), '.') ?: '0';
  }

  /**
   * Loads a card's transactions, oldest first.
   *
   * @return \Drupal\commerce_giftcard\Entity\GiftcardTransactionInterface[]
   *   The transactions.
   */
  protected function transactions(GiftcardInterface $giftcard): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_giftcard_transaction');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('giftcard', $giftcard->id())
      ->sort('id')
      ->execute();
    return array_values($storage->loadMultiple($ids));
  }

  /**
   * The comments of a card's transactions, oldest first.
   */
  protected function comments(GiftcardInterface $giftcard): array {
    return array_map(fn($transaction) => (string) $transaction->getComment(), $this->transactions($giftcard));
  }

}
