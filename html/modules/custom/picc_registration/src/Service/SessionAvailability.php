<?php

namespace Drupal\picc_registration\Service;

use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_stock\StockServiceManagerInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Counts the places left in a session or swim test slot.
 *
 * The session cards, the check before a registration form opens and the
 * handlers' checks on submit all use this, so they always agree.
 *
 * Places left = committed stock minus places held in draft carts, the
 * family's own cart included. Stock only moves when an order is placed, so
 * leaving a family's own cart out would let them add a second child to the
 * last place, and both would pass checkout.
 */
class SessionAvailability {

  /**
   * The order item type each session bundle is registered with.
   */
  const ORDER_ITEM_TYPES = [
    'activity' => 'activity_registration',
    'swim_test_slot' => 'swim_test_registration',
  ];

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly Connection $database,
    protected readonly StockServiceManagerInterface $stockServiceManager,
  ) {}

  /**
   * Whether places are counted for this variation.
   *
   * A variation is tracked when its stock service isn't "always in stock".
   * A tracked variation with no stock records has 0 places, so the card
   * and the form agree it's full.
   */
  public function isTracked(ProductVariationInterface $variation): bool {
    $service = $this->stockServiceManager->getService($variation);
    return $service && $service->getId() !== 'always_in_stock' && $service->getStockChecker();
  }

  /**
   * Committed stock: places not yet taken by a paid registration.
   */
  public function committed(ProductVariationInterface $variation): int {
    $locations = $this->entityTypeManager->getStorage('commerce_stock_location')->loadByProperties(['status' => TRUE]);
    if (!$locations) {
      return 0;
    }
    $checker = $this->stockServiceManager->getService($variation)->getStockChecker();
    return (int) $checker->getTotalStockLevel($variation, $locations);
  }

  /**
   * Places held in draft carts.
   *
   * @param int $variation_id
   *   The variation.
   * @param string $order_item_type
   *   The order item type registrations use.
   * @param int|null $uid
   *   Count only this account's carts, or NULL to count every cart.
   */
  public function heldInCarts(int $variation_id, string $order_item_type, ?int $uid = NULL): int {
    $query = $this->database->select('commerce_order_item', 'oi');
    $query->join('commerce_order__order_items', 'ooi', 'ooi.order_items_target_id = oi.order_item_id');
    $query->join('commerce_order', 'o', 'o.order_id = ooi.entity_id');
    $query->condition('oi.type', $order_item_type)
      ->condition('oi.purchased_entity', $variation_id)
      ->condition('o.state', 'draft');
    if ($uid !== NULL) {
      $query->condition('o.uid', $uid);
    }
    $query->addExpression('COUNT(*)', 'held');
    return (int) $query->execute()->fetchField();
  }

  /**
   * Places held in 1 account's own cart.
   */
  public function heldByAccount(ProductVariationInterface $variation, int $uid): int {
    $type = self::ORDER_ITEM_TYPES[$variation->bundle()] ?? NULL;
    return $type ? $this->heldInCarts((int) $variation->id(), $type, $uid) : 0;
  }

  /**
   * Places nobody has yet: not paid for and not in any cart.
   *
   * @return int|null
   *   The places left, never below 0, or NULL when places aren't counted.
   */
  public function placesLeft(ProductVariationInterface $variation): ?int {
    if (!$this->isTracked($variation)) {
      return NULL;
    }
    $type = self::ORDER_ITEM_TYPES[$variation->bundle()] ?? NULL;
    $held = $type ? $this->heldInCarts((int) $variation->id(), $type) : 0;
    return max(0, $this->committed($variation) - $held);
  }

  /**
   * The card status for a session.
   *
   * @return array
   *   With these keys:
   *   - status: 'available', 'low' or 'full'.
   *   - spots_remaining: places left, or NULL when not counted.
   *   - held: TRUE when the session is full only because of draft carts,
   *     so places may open up again when carts expire.
   */
  public function status(ProductVariationInterface $variation, int $low_threshold): array {
    $left = $this->placesLeft($variation);
    if ($left === NULL) {
      return ['status' => 'available', 'spots_remaining' => NULL, 'held' => FALSE];
    }
    if ($left <= 0) {
      return ['status' => 'full', 'spots_remaining' => 0, 'held' => $this->committed($variation) > 0];
    }
    return [
      'status' => $left <= $low_threshold ? 'low' : 'available',
      'spots_remaining' => $left,
      'held' => FALSE,
    ];
  }

}
