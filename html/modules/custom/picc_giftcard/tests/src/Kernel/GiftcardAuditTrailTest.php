<?php

namespace Drupal\Tests\picc_giftcard\Kernel;

use Drupal\commerce_giftcard\Entity\GiftcardTransaction;
use Drupal\commerce_giftcard\Entity\GiftcardType;
use Drupal\commerce_price\Price;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that every change to a card is recorded and can't be erased.
 */
#[Group('picc_giftcard')]
#[RunTestsInSeparateProcesses]
class GiftcardAuditTrailTest extends GiftcardKernelTestBase {

  /**
   * Commerce managers can edit cards, but not delete cards or transactions.
   */
  public function testManagerCantEraseHistory(): void {
    $manager = $this->createUser(['administer commerce_giftcard', 'create giftcard transaction']);
    $admin = $this->createUser(['administer commerce_giftcard', 'delete gift cards']);
    $card = $this->createGiftcard('50');
    $transaction = $this->transactions($card)[0];

    $this->assertTrue($card->access('update', $manager));
    $this->assertFalse($card->access('delete', $manager));
    $this->assertFalse($transaction->access('update', $manager));
    $this->assertFalse($transaction->access('delete', $manager));
    $this->assertTrue($transaction->access('view', $manager));

    $this->assertTrue($card->access('delete', $admin));
    $this->assertTrue($transaction->access('delete', $admin));
  }

  /**
   * A gift card type in use can't be deleted.
   */
  public function testTypeInUseCantBeDeleted(): void {
    $admin = $this->createUser(['administer commerce_giftcard_type']);
    $spare = GiftcardType::create(['id' => 'spare', 'label' => 'Spare']);
    $spare->save();
    $this->assertTrue($spare->access('delete', $admin));

    // Standard is used by a gift card amount for sale.
    $this->createGiftcardVariation('50');
    $this->assertFalse(GiftcardType::load('standard')->access('delete', $admin));

    // Complimentary is used by a card.
    $this->assertTrue(GiftcardType::load('complimentary')->access('delete', $admin));
    $this->createGiftcard('25', 'complimentary', ['field_complimentary_reason' => 'raffle_prize']);
    $this->container->get('entity_type.manager')->getAccessControlHandler('commerce_giftcard_type')->resetCache();
    $this->assertFalse(GiftcardType::load('complimentary')->access('delete', $admin));
  }

  /**
   * Transactions record who made them, whatever the form says.
   */
  public function testTransactionRecordsCurrentUser(): void {
    $card = $this->createGiftcard('0');
    $manager = $this->createUser(['administer commerce_giftcard']);
    $this->setCurrentUser($manager);

    $transaction = GiftcardTransaction::create([
      'giftcard' => $card->id(),
      'amount' => new Price('20', 'USD'),
      'comment' => 'Program cancelled, order 386',
      'uid' => $this->customer->id(),
    ]);
    $transaction->save();
    $this->assertSame((int) $manager->id(), (int) $transaction->get('uid')->target_id);
  }

  /**
   * A card made by hand starts at $0 with an "Issued" transaction.
   */
  public function testHandMadeCardIsIssued(): void {
    $card = $this->createGiftcard('40');
    $this->assertEquals(new Price('40', 'USD'), $card->getBalance());
    $transactions = $this->transactions($card);
    $this->assertCount(1, $transactions);
    $this->assertEquals(new Price('40', 'USD'), $transactions[0]->getAmount());
    $this->assertSame('Issued by hand.', (string) $transactions[0]->getComment());

    $comp = $this->createGiftcard('25', 'complimentary', [
      'field_complimentary_reason' => 'raffle_prize',
      'field_complimentary_note' => 'Spring regatta',
    ]);
    $this->assertEquals(new Price('25', 'USD'), $comp->getBalance());
    $this->assertSame(['Issued (complimentary): Raffle prize, Spring regatta.'], $this->comments($comp));
  }

  /**
   * Edits to a card show in its history as $0 transactions.
   */
  public function testCardEditsAreLogged(): void {
    $card = $this->createGiftcard('40', 'standard', ['field_recipient_name' => 'Sam']);
    $card->set('field_recipient_name', 'Alex');
    $card->set('uid', $this->customer->id());
    $card->setStatus(FALSE);
    $card->save();

    $transactions = $this->transactions($card);
    $this->assertCount(2, $transactions);
    $this->assertEquals(new Price('0', 'USD'), $transactions[1]->getAmount());
    $this->assertSame('Card turned off. Owner changed to ' . $this->customer->getDisplayName() . '. To changed.', (string) $transactions[1]->getComment());
    $this->assertEquals(new Price('40', 'USD'), $this->reloadEntity($card)->getBalance());

    // Saving with no changes adds nothing.
    $card = $this->reloadEntity($card);
    $card->save();
    $this->assertCount(2, $this->transactions($card));
  }

  /**
   * Codes are stored the way people will type them.
   */
  public function testCodeIsCleanedOnSave(): void {
    $card = $this->createGiftcard('10', 'standard', ['code' => 'abcd-efgh 2l0q']);
    $this->assertSame('ABCDEFGH2LOQ', $card->getCode());
  }

  /**
   * Add transaction finds a card by its code, with or without dashes.
   */
  public function testFindCardByCodeWithDashes(): void {
    $card = $this->createGiftcard('10', 'standard', ['code' => 'ABCDEFGHJKMN']);
    $this->setCurrentUser($this->createUser(['administer commerce_giftcard']));
    $handler = $this->container->get('plugin.manager.entity_reference_selection')->getInstance([
      'target_type' => 'commerce_giftcard',
      'handler' => 'default',
    ]);
    foreach (['ABCD-EFGH-JKMN', 'abcd-ef', 'CDEFG'] as $typed) {
      $this->assertArrayHasKey($card->id(), $handler->getReferenceableEntities($typed)['standard'] ?? [], $typed);
    }
    $this->assertEmpty($handler->getReferenceableEntities('ZZZZ-ZZZZ'));
  }

}
