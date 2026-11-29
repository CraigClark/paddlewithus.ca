<?php

namespace Drupal\Tests\picc_giftcard\Kernel;

use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\ProductVariation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the printed card, its signed link and which types can be sold.
 */
#[Group('picc_giftcard')]
#[RunTestsInSeparateProcesses]
class GiftcardCardTest extends GiftcardKernelTestBase {

  /**
   * A print link only works for its own card and code.
   */
  public function testSignedToken(): void {
    $builder = $this->container->get('picc_giftcard.card_builder');
    $card = $this->createGiftcard('50');
    $other = $this->createGiftcard('50');
    $token = $builder->signedToken($card);

    $this->assertTrue($builder->checkToken($card, $token));
    $this->assertFalse($builder->checkToken($other, $token));
    $this->assertFalse($builder->checkToken($card, $token . 'x'));

    // A new code makes the old link stop working.
    $card->setCode('NEWCODEABCDE')->save();
    $this->assertFalse($builder->checkToken($this->reloadEntity($card), $token));
  }

  /**
   * The PDF builds in both languages, with or without a graphic.
   */
  public function testPdf(): void {
    $builder = $this->container->get('picc_giftcard.card_builder');
    $card = $this->createGiftcard('250', 'standard', [
      'field_recipient_name' => 'Sam',
      'field_from_name' => 'Grandma',
      'field_giftcard_message' => 'Happy paddling',
    ]);
    $this->assertNull($builder->getGraphic());

    $html = $builder->buildHtml($card);
    $this->assertStringContainsString('Sam', $html);
    $this->assertStringContainsString('Happy paddling', $html);
    $this->assertStringContainsString("doesn't expire", $html);

    $pdf = $builder->buildPdf($card);
    $this->assertStringStartsWith('%PDF', $pdf);
    $this->assertStringStartsWith('%PDF', $builder->buildPdf($card, 'fr'));
    $this->assertMatchesRegularExpression('/^PICC-gift-card-[A-Z0-9]{4}\.pdf$/', $builder->pdfFilename($card));
  }

  /**
   * Complimentary cards can't be put on sale.
   */
  public function testComplimentaryCantBeSold(): void {
    $variation = ProductVariation::create([
      'type' => 'giftcard',
      'sku' => 'COMP-50',
      'title' => 'Free card',
      'price' => new Price('50', 'USD'),
      'commerce_giftcard_amount' => new Price('50', 'USD'),
      'commerce_giftcard_type' => 'complimentary',
    ]);
    $violations = $variation->get('commerce_giftcard_type')->validate();
    $this->assertCount(1, $violations);

    $variation->set('commerce_giftcard_type', 'standard');
    $this->assertCount(0, $variation->get('commerce_giftcard_type')->validate());
  }

}
