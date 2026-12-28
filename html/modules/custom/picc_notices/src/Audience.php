<?php

namespace Drupal\picc_notices;

use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Works out which families are in which sessions.
 *
 * A family is the account that placed the order. The rule matches the
 * roster: an order that is completed (or fulfilled). Draft, cancelled and
 * refunded orders don't count. Blocked accounts never get notices.
 */
class Audience {

  /**
   * Order states that put a child on the roster.
   */
  const STATES = ['completed', 'fulfillment'];

  /**
   * Variation types that are sessions.
   */
  const SESSION_TYPES = ['activity', 'swim_test_slot'];

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly TimeInterface $time,
  ) {}

  /**
   * Returns the families in the given sessions.
   *
   * @param int[] $variation_ids
   *   Session (variation) IDs.
   *
   * @return array
   *   Keyed by account ID: ['mail' => string, 'langcode' => string,
   *   'sessions' => [variation ID => [child first names]]].
   */
  public function families(array $variation_ids): array {
    $variation_ids = array_values(array_filter(array_map('intval', $variation_ids)));
    if (!$variation_ids) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('commerce_order_item');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('purchased_entity', $variation_ids, 'IN')
      ->condition('order_id.entity.state', self::STATES, 'IN')
      ->sort('order_item_id')
      ->execute();
    $families = [];
    foreach ($storage->loadMultiple($ids) as $item) {
      $order = $item->getOrder();
      $account = $order?->getCustomer();
      if (!$account || $account->isAnonymous() || $account->isBlocked() || !$account->getEmail()) {
        continue;
      }
      $uid = (int) $account->id();
      $families[$uid] ??= [
        'mail' => $account->getEmail(),
        'langcode' => $account->getPreferredLangcode(),
        'sessions' => [],
      ];
      $families[$uid]['sessions'][(int) $item->getPurchasedEntityId()][] = $this->childName($item);
    }
    return $families;
  }

  /**
   * Whether an account still has a child in any of these sessions.
   */
  public function isInSessions(int $uid, array $variation_ids): ?array {
    return $this->families($variation_ids)[$uid] ?? NULL;
  }

  /**
   * The child's first name, or the profile label if there's no name field.
   */
  protected function childName(OrderItemInterface $item): string {
    if (!$item->hasField('field_participant') || !($profile = $item->get('field_participant')->entity)) {
      return '';
    }
    if ($profile->hasField('field_name') && !$profile->get('field_name')->isEmpty()) {
      $given = trim((string) $profile->get('field_name')->given);
      if ($given !== '') {
        return $given;
      }
    }
    return (string) $profile->label();
  }

  /**
   * Sessions that start after $today and on or before $last.
   *
   * @return int[]
   *   Paddling session IDs of the given programs.
   */
  public function startingBetween(array $product_ids, string $today, string $last): array {
    if (!$product_ids) {
      return [];
    }
    return array_map('intval', array_values($this->entityTypeManager->getStorage('commerce_product_variation')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'activity')
      ->condition('product_id', $product_ids, 'IN')
      ->condition('field_date_range.value', $today, '>')
      ->condition('field_date_range.value', $last, '<=')
      ->execute()));
  }

  /**
   * All sessions of the given programs that end on or after $since.
   *
   * @return int[]
   *   Session IDs.
   */
  public function sessionsOfPrograms(array $product_ids, string $since): array {
    if (!$product_ids) {
      return [];
    }
    $query = $this->entityTypeManager->getStorage('commerce_product_variation')->getQuery()->accessCheck(FALSE);
    $query->condition('product_id', $product_ids, 'IN');
    $or = $query->orConditionGroup()
      ->condition($query->andConditionGroup()->condition('type', 'activity')->condition('field_date_range.end_value', $since, '>='))
      ->condition($query->andConditionGroup()->condition('type', 'swim_test_slot')->condition('field_date', $since, '>='));
    return array_map('intval', array_values($query->condition($or)->execute()));
  }

  /**
   * Sessions that run on any day from $from to $to.
   *
   * @return int[]
   *   Session IDs: paddling sessions whose dates overlap, and swim test
   *   slots on one of those days.
   */
  public function sessionsOnDates(string $from, string $to): array {
    if ($to < $from) {
      [$from, $to] = [$to, $from];
    }
    $query = $this->entityTypeManager->getStorage('commerce_product_variation')->getQuery()->accessCheck(FALSE);
    $or = $query->orConditionGroup()
      ->condition($query->andConditionGroup()
        ->condition('type', 'activity')
        ->condition('field_date_range.value', $to, '<=')
        ->condition('field_date_range.end_value', $from, '>='))
      ->condition($query->andConditionGroup()
        ->condition('type', 'swim_test_slot')
        ->condition('field_date', [$from, $to], 'BETWEEN'));
    return array_map('intval', array_values($query->condition($or)->execute()));
  }

  /**
   * Today's date where the club is, as Y-m-d.
   */
  public function today(): string {
    $timezone = $this->configFactory->get('system.date')->get('timezone.default') ?: 'America/Toronto';
    return (new \DateTimeImmutable('@' . $this->time->getRequestTime()))->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d');
  }

}
