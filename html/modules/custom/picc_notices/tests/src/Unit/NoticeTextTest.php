<?php

namespace Drupal\Tests\picc_notices\Unit;

use Drupal\picc_notices\NoticeText;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests language choice, placeholders, name lists and the sending budget.
 */
#[Group('picc_notices')]
class NoticeTextTest extends UnitTestCase {

  /**
   * French only when the family prefers it and both French texts exist.
   */
  public function testLanguage(): void {
    $this->assertSame('fr', NoticeText::language('fr', 'Sujet', '<p>Texte</p>'));
    $this->assertSame('en', NoticeText::language('fr', '', '<p>Texte</p>'), 'No French subject: English.');
    $this->assertSame('en', NoticeText::language('fr', 'Sujet', '<p> </p>'), 'An empty French message: English.');
    $this->assertSame('en', NoticeText::language('en', 'Sujet', '<p>Texte</p>'));
    $this->assertSame('en', NoticeText::language(NULL, 'Sujet', 'Texte'));
  }

  /**
   * Placeholders are filled in, escaped in the message, and unknown ones left.
   */
  public function testReplace(): void {
    $values = ['{children}' => 'Léa & <Noah>', '{location}' => "Beach 2\nNorth side"];
    $this->assertSame('Léa & <Noah> at Beach 2' . "\n" . 'North side', NoticeText::replace('{children} at {location}', $values, FALSE));
    $this->assertSame('Léa &amp; &lt;Noah&gt; at Beach 2<br>' . "\n" . 'North side', NoticeText::replace('{children} at {location}', $values, TRUE));
    $this->assertSame('Starts  {unknown}', NoticeText::replace('Starts {start_date} {unknown}', [], TRUE), 'A missing value is empty. Unknown placeholders stay.');
  }

  /**
   * Names are joined the way people write them.
   */
  public function testNames(): void {
    $this->assertSame('', NoticeText::names([], 'en'));
    $this->assertSame('Mia', NoticeText::names(['Mia', 'Mia', ' '], 'en'), 'A child in 2 sessions is named once.');
    $this->assertSame('Léa and Noah', NoticeText::names(['Léa', 'Noah'], 'en'));
    $this->assertSame('Léa, Noah et Zoé', NoticeText::names(['Léa', 'Noah', 'Zoé'], 'fr'));
  }

  /**
   * The budget is the smallest of the 4 limits, never below 0.
   */
  public function testBudget(): void {
    $this->assertSame(10, NoticeText::budget(10, 40, 80, 0, 0, 300, 100));
    $this->assertSame(5, NoticeText::budget(10, 40, 80, 0, 75, 300, 100), 'Other site mail uses up the hourly ceiling.');
    $this->assertSame(2, NoticeText::budget(10, 40, 80, 38, 38, 300, 100), 'Notices this hour use up the notice cap.');
    $this->assertSame(0, NoticeText::budget(10, 40, 80, 0, 95, 300, 100), 'Never below 0.');
    $this->assertSame(4, NoticeText::budget(10, 40, 80, 0, 0, 300, 296), 'The last 24 hours use up the daily ceiling.');
    $this->assertSame(0, NoticeText::budget(10, 40, 80, 0, 0, 300, 450), 'Receipts can pass the daily ceiling. Notices stop.');
  }

  /**
   * Delivery estimates.
   */
  public function testMinutes(): void {
    $this->assertSame(0, NoticeText::minutes(0, 40, 300, 0));
    $this->assertSame(45, NoticeText::minutes(20, 40, 300, 0));
    $this->assertSame(315, NoticeText::minutes(200, 40, 300, 0));
    $this->assertSame(PHP_INT_MAX, NoticeText::minutes(5, 0, 300, 0));
    $this->assertSame(PHP_INT_MAX, NoticeText::minutes(5, 40, 0, 0));
    $this->assertSame(465, NoticeText::minutes(300, 40, 300, 0), 'Exactly one day of room.');
    $this->assertSame(1440 + 45, NoticeText::minutes(320, 40, 300, 0), '20 wait for the next day.');
    $this->assertSame(1440 + 45, NoticeText::minutes(20, 40, 300, 400), 'No room left today.');
    $this->assertSame(2880 + 45, NoticeText::minutes(620, 40, 300, 0), '2 more days.');
  }

}
