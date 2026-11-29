<?php

namespace Drupal\picc_giftcard_test;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\picc_giftcard\GiftcardMailer;

/**
 * Stands in for the gift card mailer and records what it was asked to send.
 *
 * The order subscriber catches mail errors so they never block an order.
 * Without this, a broken send would pass the tests silently.
 */
class RecordingMailer extends GiftcardMailer {

  /**
   * Each call to sendForOrder(): order ID, card IDs and language.
   */
  protected array $orderCalls = [];

  public function __construct() {}

  /**
   * Returns the recorded sendForOrder() calls.
   */
  public function getOrderCalls(): array {
    return $this->orderCalls;
  }

  /**
   * {@inheritdoc}
   */
  public function sendForOrder(OrderInterface $order, array $giftcards, ?string $langcode = NULL): bool {
    $this->orderCalls[] = [
      'order' => $order->id(),
      'cards' => array_map(fn($card) => $card->id(), $giftcards),
      'langcode' => $langcode,
    ];
    return TRUE;
  }

}
