<?php

namespace Drupal\picc_registration\Service;

use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_stock\StockServiceManagerInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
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
 *
 * Sprint sessions that share coaches use training groups instead of stock.
 * A training group is a taxonomy term with a spot limit. Each registration
 * takes 1 spot in every group its session picks. A group's places left =
 * its limit minus registrations in every session that uses it: paid orders
 * and draft carts. A canceled order frees its spot. A session's places left
 * are the lowest among its groups.
 */
class SessionAvailability {

  /**
   * The order item type each session bundle is registered with.
   */
  const ORDER_ITEM_TYPES = [
    'activity' => 'activity_registration',
    'swim_test_slot' => 'swim_test_registration',
  ];

  /**
   * The session field that lists its training groups.
   */
  const GROUPS_FIELD = 'field_training_groups';

  /**
   * The group's spot limit on the training group term.
   */
  const SPOTS_FIELD = 'field_spots';

  /**
   * The lock every session with training groups shares.
   *
   * 2 sessions can share a group, so a lock per session wouldn't stop both
   * from selling its last spot at once.
   */
  const GROUPS_LOCK = 'picc_registration_training_groups';

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly Connection $database,
    protected readonly StockServiceManagerInterface $stockServiceManager,
    protected readonly EntityFieldManagerInterface $entityFieldManager,
  ) {}

  /**
   * Whether places are counted for this variation.
   *
   * A variation with training groups is always tracked. Otherwise it's
   * tracked when its stock service isn't "always in stock". A tracked
   * variation with no stock records has 0 places, so the card and the form
   * agree it's full.
   */
  public function isTracked(ProductVariationInterface $variation): bool {
    if ($this->groupIds($variation)) {
      return TRUE;
    }
    $service = $this->stockServiceManager->getService($variation);
    return $service && $service->getId() !== 'always_in_stock' && $service->getStockChecker();
  }

  /**
   * The ids of the training groups a session picks.
   *
   * @return int[]
   *   The term ids, or an empty array for a session that uses stock.
   */
  public function groupIds(ProductVariationInterface $variation): array {
    if (!$variation->hasField(static::GROUPS_FIELD)) {
      return [];
    }
    $ids = array_map('intval', array_column($variation->get(static::GROUPS_FIELD)->getValue(), 'target_id'));
    return array_values(array_unique(array_filter($ids)));
  }

  /**
   * The name of the lock to hold while checking places and adding to a cart.
   */
  public function lockName(ProductVariationInterface $variation): string {
    return $this->groupIds($variation) ? static::GROUPS_LOCK : 'picc_registration_stock_' . $variation->id();
  }

  /**
   * Counts for 1 training group.
   *
   * @return array
   *   With these keys:
   *   - limit: the group's spots. 0 when the group is gone or has no limit,
   *     so a session that points at a deleted group shows as full.
   *   - paid: registrations in orders that aren't drafts or canceled.
   *   - held: registrations in draft carts.
   */
  public function groupCounts(int $group_id): array {
    $term = $this->entityTypeManager->getStorage('taxonomy_term')->load($group_id);
    $limit = $term && $term->hasField(static::SPOTS_FIELD) ? (int) $term->get(static::SPOTS_FIELD)->value : 0;

    $sessions = $this->sessionsQuery([$group_id]);

    $query = $this->database->select('commerce_order_item', 'oi');
    $query->join('commerce_order__order_items', 'ooi', 'ooi.order_items_target_id = oi.order_item_id');
    $query->join('commerce_order', 'o', 'o.order_id = ooi.entity_id');
    $query->condition('oi.type', static::ORDER_ITEM_TYPES['activity'])
      ->condition('oi.purchased_entity', $sessions, 'IN')
      ->condition('o.state', 'canceled', '<>');
    $query->addField('o', 'state');
    $query->addExpression('COUNT(*)', 'registrations');
    $query->groupBy('o.state');
    $by_state = $query->execute()->fetchAllKeyed();
    $held = (int) ($by_state['draft'] ?? 0);
    unset($by_state['draft']);
    return ['limit' => $limit, 'paid' => (int) array_sum($by_state), 'held' => $held];
  }

  /**
   * The ids of every session that uses any of these training groups.
   *
   * @param int[] $group_ids
   *   The training group term ids.
   *
   * @return int[]
   *   The session (variation) ids, sessions in the Trash included.
   */
  public function sessionIds(array $group_ids): array {
    if (!$group_ids) {
      return [];
    }
    return array_map('intval', $this->sessionsQuery($group_ids)->execute()->fetchCol());
  }

  /**
   * How many registrations a session has in orders that aren't canceled.
   *
   * Carts count too: they hold a spot in the session's groups.
   */
  public function registrationCount(ProductVariationInterface $variation): int {
    if ($variation->isNew()) {
      return 0;
    }
    $query = $this->database->select('commerce_order_item', 'oi');
    $query->join('commerce_order__order_items', 'ooi', 'ooi.order_items_target_id = oi.order_item_id');
    $query->join('commerce_order', 'o', 'o.order_id = ooi.entity_id');
    $query->condition('oi.purchased_entity', $variation->id())
      ->condition('o.state', 'canceled', '<>');
    return (int) $query->countQuery()->execute()->fetchField();
  }

  /**
   * A query for the ids of every session that has training groups.
   *
   * @return \Drupal\Core\Database\Query\SelectInterface|null
   *   The query, or NULL when the field doesn't exist.
   */
  public function groupedSessionsQuery(): ?SelectInterface {
    $definitions = $this->entityFieldManager->getFieldStorageDefinitions('commerce_product_variation');
    if (!isset($definitions[static::GROUPS_FIELD])) {
      return NULL;
    }
    $table = $this->entityTypeManager->getStorage('commerce_product_variation')->getTableMapping()->getFieldTableName(static::GROUPS_FIELD);
    return $this->database->select($table, 'g')
      ->fields('g', ['entity_id'])
      ->condition('g.deleted', 0)
      ->distinct();
  }

  /**
   * A query for the ids of the sessions that use these training groups.
   *
   * It reads the field table, not an entity query, so a session in the Trash
   * still counts its registrations: the Trash hides it from entity queries.
   */
  protected function sessionsQuery(array $group_ids): SelectInterface {
    $storage = $this->entityTypeManager->getStorage('commerce_product_variation');
    $mapping = $storage->getTableMapping();
    $table = $mapping->getFieldTableName(static::GROUPS_FIELD);
    $column = $mapping->getFieldColumnName($this->entityFieldManager->getFieldStorageDefinitions('commerce_product_variation')[static::GROUPS_FIELD], 'target_id');
    return $this->database->select($table, 'g')
      ->fields('g', ['entity_id'])
      ->condition('g.' . $column, $group_ids, 'IN')
      ->condition('g.deleted', 0)
      ->distinct();
  }

  /**
   * Places left in a session with training groups: the lowest among them.
   *
   * @return array
   *   With these keys:
   *   - left: places nobody has, never below 0.
   *   - unpaid_left: places not taken by a paid registration.
   */
  protected function groupPlaces(array $group_ids): array {
    $left = NULL;
    $unpaid_left = NULL;
    foreach ($group_ids as $group_id) {
      $counts = $this->groupCounts($group_id);
      $group_left = $counts['limit'] - $counts['paid'] - $counts['held'];
      $group_unpaid = $counts['limit'] - $counts['paid'];
      $left = $left === NULL ? $group_left : min($left, $group_left);
      $unpaid_left = $unpaid_left === NULL ? $group_unpaid : min($unpaid_left, $group_unpaid);
    }
    return ['left' => max(0, (int) $left), 'unpaid_left' => max(0, (int) $unpaid_left)];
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
    if ($group_ids = $this->groupIds($variation)) {
      return $this->groupPlaces($group_ids)['left'];
    }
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
      $group_ids = $this->groupIds($variation);
      $held = $group_ids ? $this->groupPlaces($group_ids)['unpaid_left'] > 0 : $this->committed($variation) > 0;
      return ['status' => 'full', 'spots_remaining' => 0, 'held' => $held];
    }
    return [
      'status' => $left <= $low_threshold ? 'low' : 'available',
      'spots_remaining' => $left,
      'held' => FALSE,
    ];
  }

}
