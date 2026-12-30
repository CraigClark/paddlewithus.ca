<?php

namespace Drupal\Tests\picc_attendance\Kernel;

use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_order\Entity\OrderItemType;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductType;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\picc_attendance\Entity\Attendance;
use Drupal\picc_attendance\Entity\AttendanceInterface;
use Drupal\profile\Entity\Profile;
use Drupal\profile\Entity\ProfileType;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who can view, edit, record and reset attendance.
 *
 * Coaches record today's attendance and nothing else. Past records hold
 * pickup names and notes, so a coach must not reach them by URL.
 */
#[Group('picc_attendance')]
#[RunTestsInSeparateProcesses]
class AttendanceAccessTest extends OrderKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'datetime',
    'datetime_range',
    'options',
    'profile',
    'picc_attendance',
  ];

  /**
   * Permission sets, as the site's roles have them.
   */
  protected UserInterface $coach;
  protected UserInterface $manager;
  protected UserInterface $admin;
  protected UserInterface $athlete;

  /**
   * Today, as the checker sees it.
   */
  protected string $today;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The club charges in Canadian dollars.
    $this->container->get('commerce_price.currency_importer')->import('CAD');
    $this->store->setDefaultCurrencyCode('CAD')->save();
    $this->installEntitySchema('profile');
    $this->installEntitySchema('picc_attendance');
    $this->config('system.date')->set('timezone.default', 'America/Toronto')->save();

    ProfileType::create(['id' => 'participant', 'label' => 'Participant'])->save();
    OrderItemType::create(['id' => 'activity_registration', 'label' => 'Activity registration', 'purchasableEntityType' => 'commerce_product_variation', 'orderType' => 'default'])->save();
    OrderItemType::create(['id' => 'giftcard_purchase', 'label' => 'Gift card', 'purchasableEntityType' => 'commerce_product_variation', 'orderType' => 'default'])->save();
    ProductVariationType::create(['id' => 'activity', 'label' => 'Activity', 'orderItemType' => 'activity_registration', 'generateTitle' => FALSE])->save();
    ProductType::create(['id' => 'activity', 'label' => 'Activity', 'variationTypes' => ['activity']])->save();
    $this->addField('commerce_order_item', 'activity_registration', 'field_participant', 'entity_reference', ['target_type' => 'profile']);
    $this->addField('commerce_product_variation', 'activity', 'field_date_range', 'daterange', ['datetime_type' => 'date']);
    $this->addField('commerce_product', 'activity', 'field_track_attendance', 'boolean');

    // User 1 bypasses access checks, so use it up first.
    $this->createUser();
    $this->coach = $this->createUser(['record picc attendance']);
    $this->manager = $this->createUser(['record picc attendance', 'view picc attendance history']);
    $this->admin = $this->createUser(['administer picc attendance']);
    $this->athlete = $this->createUser(['access content']);
    $this->today = $this->container->get('picc_attendance.access_checker')->today();
  }

  /**
   * Adds a field to a bundle.
   */
  protected function addField(string $entity_type, string $bundle, string $name, string $type, array $storage_settings = []): void {
    if (!FieldStorageConfig::loadByName($entity_type, $name)) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => $entity_type, 'type' => $type, 'settings' => $storage_settings])->save();
    }
    FieldConfig::create(['field_name' => $name, 'entity_type' => $entity_type, 'bundle' => $bundle, 'label' => $name])->save();
  }

  /**
   * A date this many days from today.
   */
  protected function day(int $offset): string {
    return (new \DateTimeImmutable($this->today))->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format('Y-m-d');
  }

  /**
   * Registers a child in a session running from $start to $end days from today.
   */
  protected function registration(int $start = -2, int $end = 2, bool $track = TRUE, string $state = 'completed', string $bundle = 'activity_registration'): OrderItemInterface {
    $variation = ProductVariation::create([
      'type' => 'activity',
      'sku' => $this->randomMachineName(),
      'title' => 'Session',
      'price' => new Price('100', 'CAD'),
      'field_date_range' => ['value' => $this->day($start), 'end_value' => $this->day($end)],
    ]);
    $variation->save();
    Product::create(['type' => 'activity', 'title' => 'Camp', 'stores' => [$this->store], 'variations' => [$variation], 'field_track_attendance' => (int) $track])->save();
    $family = $this->createUser();
    $profile = Profile::create(['type' => 'participant', 'uid' => $family->id()]);
    $profile->save();
    $values = ['type' => $bundle, 'purchased_entity' => $this->reloadEntity($variation), 'quantity' => 1, 'unit_price' => new Price('100', 'CAD')];
    if ($bundle === 'activity_registration') {
      $values['field_participant'] = $profile->id();
    }
    $item = OrderItem::create($values);
    $item->save();
    Order::create(['type' => 'default', 'store_id' => $this->store->id(), 'uid' => $family->id(), 'state' => $state, 'order_items' => [$item]])->save();
    return $this->reloadEntity($item);
  }

  /**
   * An attendance record for a registration on a given day.
   */
  protected function record(OrderItemInterface $item, int $day = 0, bool $in = TRUE, bool $out = FALSE): AttendanceInterface {
    $attendance = Attendance::create([
      'order_item' => $item->id(),
      'participant' => $item->get('field_participant')->target_id,
      'product' => $item->getPurchasedEntity()->getProductId(),
      'date' => $this->day($day),
      'check_in_at' => $in ? time() - 3600 : NULL,
      'check_out_at' => $out ? time() : NULL,
    ]);
    $attendance->save();
    return $attendance;
  }

  /**
   * Entity access: coaches can't view or edit a record page.
   */
  public function testEntityAccess(): void {
    $record = $this->record($this->registration(), -10, TRUE, TRUE);
    $expected = [
      // view, update, delete.
      'coach' => [FALSE, FALSE, FALSE],
      'manager' => [TRUE, FALSE, FALSE],
      'admin' => [TRUE, TRUE, TRUE],
      'athlete' => [FALSE, FALSE, FALSE],
    ];
    foreach ($expected as $who => [$view, $update, $delete]) {
      $this->assertSame($view, $record->access('view', $this->$who), "$who view");
      $this->assertSame($update, $record->access('update', $this->$who), "$who update");
      $this->assertSame($delete, $record->access('delete', $this->$who), "$who delete");
    }
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler('picc_attendance');
    $this->assertTrue($handler->createAccess(NULL, $this->coach), 'Coaches create records by checking in.');
    $this->assertFalse($handler->createAccess(NULL, $this->athlete));
  }

  /**
   * Check-in and check-out: coaches only on a session day, managers any day.
   */
  public function testCheckInWindow(): void {
    $checker = $this->container->get('picc_attendance.access_checker');
    $running = $this->registration(-2, 2);
    $over = $this->registration(-10, -1);
    $future = $this->registration(1, 5);
    $today_only = $this->registration(0, 0);

    $this->assertTrue($checker->canCheckIn($running, $this->coach)->isAllowed());
    $this->assertTrue($checker->canCheckOut($today_only, $this->coach)->isAllowed(), 'A 1-day session, today.');
    $this->assertFalse($checker->canCheckIn($over, $this->coach)->isAllowed(), 'Coach, session over.');
    $this->assertFalse($checker->canCheckOut($future, $this->coach)->isAllowed(), 'Coach, session not started.');
    $this->assertTrue($checker->canCheckIn($over, $this->manager)->isAllowed(), 'Managers fix past days.');
    $this->assertTrue($checker->canCheckIn($future, $this->admin)->isAllowed());
    $this->assertFalse($checker->canCheckIn($running, $this->athlete)->isAllowed(), 'No permission.');
  }

  /**
   * Only paid registrations in programs that track attendance are eligible.
   */
  public function testEligibility(): void {
    $checker = $this->container->get('picc_attendance.access_checker');
    $this->assertTrue($checker->isOrderItemEligible($this->registration()));
    $this->assertTrue($checker->isOrderItemEligible($this->registration(-2, 2, TRUE, 'fulfillment')));
    $this->assertFalse($checker->isOrderItemEligible($this->registration(-2, 2, FALSE)), 'Tracking off.');
    $this->assertFalse($checker->isOrderItemEligible($this->registration(-2, 2, TRUE, 'draft')), 'Unpaid.');
    $this->assertFalse($checker->isOrderItemEligible($this->registration(-2, 2, TRUE, 'canceled')), 'Cancelled.');
    $this->assertFalse($checker->isOrderItemEligible($this->registration(-2, 2, TRUE, 'completed', 'giftcard_purchase')), 'Not a registration.');
    $this->assertFalse($checker->canCheckIn($this->registration(-2, 2, FALSE), $this->admin)->isAllowed(), 'Even admins can\'t record an ineligible item.');
  }

  /**
   * Reset: coaches only today, only a filled slot, check-out before check-in.
   */
  public function testReset(): void {
    $checker = $this->container->get('picc_attendance.access_checker');
    $item = $this->registration(-5, 5);
    $in_only = $this->record($item, 0, TRUE, FALSE);
    $in_and_out = $this->record($this->registration(-5, 5), 0, TRUE, TRUE);
    $yesterday = $this->record($this->registration(-5, 5), -1, TRUE, TRUE);
    $in = AttendanceInterface::SLOT_CHECK_IN;
    $out = AttendanceInterface::SLOT_CHECK_OUT;

    $this->assertTrue($checker->canReset($in_only, $in, $this->coach)->isAllowed());
    $this->assertFalse($checker->canReset($in_only, $out, $this->coach)->isAllowed(), 'Nothing to reset.');
    $this->assertTrue($checker->canReset($in_and_out, $out, $this->coach)->isAllowed());
    $result = $checker->canReset($in_and_out, $in, $this->coach);
    $this->assertFalse($result->isAllowed(), 'Check-out has to be reset first.');
    $this->assertSame('Reset check-out first.', $result->getReason());
    $this->assertFalse($checker->canReset($yesterday, $out, $this->coach)->isAllowed(), 'Coaches only reset today.');
    $this->assertFalse($checker->canReset($in_only, 'lunch', $this->admin)->isAllowed(), 'Unknown slot.');

    $this->assertTrue($checker->canReset($in_and_out, $in, $this->manager)->isAllowed(), 'Managers can reset in any order.');
    $this->assertTrue($checker->canReset($yesterday, $in, $this->admin)->isAllowed(), 'Admins can fix past days.');
    $this->assertFalse($checker->canReset($in_only, $out, $this->admin)->isAllowed(), 'Nothing to reset, even for admins.');
    $this->assertFalse($checker->canReset($in_only, $in, $this->athlete)->isAllowed());
  }

}
