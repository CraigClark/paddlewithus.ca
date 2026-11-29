<?php

namespace Drupal\Tests\picc_giftcard\Kernel;

use Drupal\commerce_order\Adjustment;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Price;
use Drupal\picc_giftcard\OrderProcessor\GiftcardGuardProcessor;
use PHPUnit\Framework\Attributes\Group;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what gift cards do to orders: paying, placing and cancelling.
 */
#[Group('picc_giftcard')]
#[RunTestsInSeparateProcesses]
class GiftcardOrderTest extends GiftcardKernelTestBase {

  /**
   * A card pays for programs but never for gift card lines.
   */
  public function testCardDoesNotPayForGiftcards(): void {
    $variation = $this->createGiftcardVariation('50');
    $card = $this->createGiftcard('500');
    $order = $this->createOrder([
      $this->createProgramItem('100'),
      $this->createGiftcardItem($variation),
    ], [$card]);

    $this->assertSame('100', $this->giftcardCoverage($order));
    $this->assertEquals(new Price('50', 'USD'), $order->getTotalPrice());
  }

  /**
   * An order that only buys gift cards can't be paid with a card.
   */
  public function testCardOnGiftcardOnlyOrder(): void {
    $variation = $this->createGiftcardVariation('50');
    $card = $this->createGiftcard('500');
    $order = $this->createOrder([$this->createGiftcardItem($variation, 2)], [$card]);

    $this->assertSame('0', $this->giftcardCoverage($order));
    $this->assertEquals(new Price('100', 'USD'), $order->getTotalPrice());
  }

  /**
   * Two cards share what's left in the order they were applied.
   */
  public function testTwoCardsWithGiftcardLine(): void {
    $variation = $this->createGiftcardVariation('50');
    $first = $this->createGiftcard('60');
    $second = $this->createGiftcard('60');
    $order = $this->createOrder([
      $this->createProgramItem('100'),
      $this->createGiftcardItem($variation),
    ], [$first, $second]);

    $by_card = [];
    foreach ($order->getAdjustments() as $adjustment) {
      if ($adjustment->getType() === 'commerce_giftcard') {
        $by_card[$adjustment->getSourceId()] = $adjustment->getAmount()->getNumber();
      }
    }
    $this->assertEquals(-60, (float) $by_card[$first->id()]);
    $this->assertEquals(-40, (float) $by_card[$second->id()]);
    $this->assertEquals(new Price('50', 'USD'), $order->getTotalPrice());
  }

  /**
   * A card that was turned off is taken off the order.
   */
  public function testDisabledCardIsRemoved(): void {
    $card = $this->createGiftcard('50');
    $order = $this->createOrder([$this->createProgramItem('100')], [$card]);
    $this->assertSame('50', $this->giftcardCoverage($order));

    $card->setStatus(FALSE)->save();
    $order = $this->refresh($order);
    $this->assertTrue($order->get('commerce_giftcards')->isEmpty());
    $this->assertSame('0', $this->giftcardCoverage($order));
    $this->assertEquals(new Price('100', 'USD'), $order->getTotalPrice());
  }

  /**
   * Promotions never discount a gift card line.
   */
  public function testPromotionRemovedFromGiftcardLine(): void {
    $variation = $this->createGiftcardVariation('100');
    // A "display inclusive" 10% promotion lowers the unit price to $90 and
    // records the $10 as an included adjustment.
    $giftcard_item = $this->createGiftcardItem($variation, 1, ['unit_price' => new Price('90', 'USD')]);
    $giftcard_item->addAdjustment(new Adjustment([
      'type' => 'promotion',
      'label' => '10% off',
      'amount' => new Price('-10', 'USD'),
      'included' => TRUE,
    ]));
    $program_item = $this->createProgramItem('100');
    $program_item->addAdjustment(new Adjustment([
      'type' => 'promotion',
      'label' => '10% off',
      'amount' => new Price('-10', 'USD'),
    ]));
    $giftcard_item->save();
    $program_item->save();
    $order = $this->createOrder([]);
    $order->setItems([$giftcard_item, $program_item]);

    (new GiftcardGuardProcessor())->process($order);

    [$giftcard_item, $program_item] = $order->getItems();
    $this->assertEquals(new Price('100', 'USD'), $giftcard_item->getUnitPrice());
    $this->assertEmpty($giftcard_item->getAdjustments(['promotion']));
    // Programs keep their discount.
    $this->assertCount(1, $program_item->getAdjustments(['promotion']));
  }

  /**
   * Placing an order finishes the cards it bought and records card use.
   */
  public function testPlaceOrder(): void {
    [$order, $redeemed] = $this->placeMixedOrder();

    // The redeemed card paid $30 and the note uses the order number.
    $redeemed = $this->reloadEntity($redeemed);
    $this->assertEquals(new Price('0', 'USD'), $redeemed->getBalance());
    $comments = $this->comments($redeemed);
    $this->assertSame('Used on order TEST-7.', end($comments));

    // Two cards were made for the customer, with To, From and the message.
    $bought = $this->boughtCards($order);
    $this->assertCount(2, $bought);
    foreach ($bought as $card) {
      $this->assertSame('standard', $card->bundle());
      $this->assertEquals(new Price('50', 'USD'), $card->getBalance());
      $this->assertSame((int) $this->customer->id(), (int) $card->getOwnerId());
      $this->assertSame('Sam', $card->get('field_recipient_name')->value);
      $this->assertSame('Grandma', $card->get('field_from_name')->value);
      $this->assertSame('Happy paddling', $card->get('field_giftcard_message')->value);
      // Filling To, From and message from the order isn't logged as a change.
      $this->assertCount(1, $this->transactions($card));
    }

    // The buyer gets one email with both cards.
    $calls = $this->mailer()->getOrderCalls();
    $this->assertCount(1, $calls);
    $this->assertSame((string) $order->id(), (string) $calls[0]['order']);
    $this->assertEqualsCanonicalizing(array_map(fn($card) => $card->id(), $bought), $calls[0]['cards']);
  }

  /**
   * A card sold below its value still carries the full value.
   */
  public function testSaleCardGetsFullValue(): void {
    $variation = $this->createGiftcardVariation('225', '250');
    $order = $this->createOrder([$this->createGiftcardItem($variation)]);
    $this->assertEquals(new Price('225', 'USD'), $order->getTotalPrice());
    $order->getState()->applyTransitionById('place');
    $order->save();

    $bought = $this->boughtCards($order);
    $this->assertCount(1, $bought);
    $this->assertEquals(new Price('250', 'USD'), $bought[0]->getBalance());
  }

  /**
   * Cancelling an order returns card money and turns off cards it bought.
   */
  public function testCancelOrder(): void {
    [$order, $redeemed] = $this->placeMixedOrder();
    $order = $this->reloadEntity($order);
    $order->getState()->applyTransitionById('cancel');
    $order->save();

    $redeemed = $this->reloadEntity($redeemed);
    $this->assertEquals(new Price('30', 'USD'), $redeemed->getBalance());
    $comments = $this->comments($redeemed);
    $this->assertSame('Returned: order TEST-7 cancelled.', end($comments));

    foreach ($this->boughtCards($order) as $card) {
      $this->assertFalse($card->isEnabled());
      $comments = $this->comments($card);
      $this->assertSame('Order TEST-7 that bought this card was cancelled. Card turned off with $50.00 on it.', end($comments));
      // One note only, not also the generic "Card turned off."
      $this->assertNotContains('Card turned off.', $comments);
    }

    // Running the cancel handling again returns nothing more.
    $workflow = $order->getState()->getWorkflow();
    $event = new WorkflowTransitionEvent($workflow->getTransition('cancel'), $workflow, $order, 'state');
    $this->container->get('picc_giftcard.order_subscriber')->onCancel($event);
    $redeemed = $this->reloadEntity($redeemed);
    $this->assertEquals(new Price('30', 'USD'), $redeemed->getBalance());
    $this->assertCount(1, array_filter($this->comments($redeemed), fn($comment) => str_starts_with($comment, 'Returned:')));
  }

  /**
   * Places an order with a program, two $50 gift cards and a $30 card used.
   *
   * @return array
   *   The placed order and the card used to pay.
   */
  protected function placeMixedOrder(): array {
    $variation = $this->createGiftcardVariation('50');
    $redeemed = $this->createGiftcard('30');
    $order = $this->createOrder([
      $this->createProgramItem('100'),
      $this->createGiftcardItem($variation, 2, [
        'field_recipient_name' => 'Sam',
        'field_from_name' => 'Grandma',
        'field_giftcard_message' => 'Happy paddling',
      ]),
    ], [$redeemed]);
    $this->assertSame('30', $this->giftcardCoverage($order));
    $this->assertEquals(new Price('170', 'USD'), $order->getTotalPrice());

    $order->setOrderNumber('TEST-7');
    $order->getState()->applyTransitionById('place');
    $order->save();
    return [$order, $redeemed];
  }

  /**
   * Loads the cards an order bought.
   *
   * @return \Drupal\commerce_giftcard\Entity\GiftcardInterface[]
   *   The cards.
   */
  protected function boughtCards(OrderInterface $order): array {
    $item_ids = [];
    foreach ($order->getItems() as $item) {
      if ($item->bundle() === 'giftcard_purchase') {
        $item_ids[] = $item->id();
      }
    }
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_giftcard_transaction');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('reference_type', 'commerce_order_item')
      ->condition('reference_id', $item_ids, 'IN')
      ->execute();
    $cards = [];
    foreach ($storage->loadMultiple($ids) as $transaction) {
      // loadUnchanged() skips the entity cache, so unsaved changes don't count.
      $cards[$transaction->getGiftcardId()] = $this->container->get('entity_type.manager')->getStorage('commerce_giftcard')->loadUnchanged($transaction->getGiftcardId());
    }
    return array_values($cards);
  }

}
