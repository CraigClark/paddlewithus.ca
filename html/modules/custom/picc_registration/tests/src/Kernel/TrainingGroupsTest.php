<?php

namespace Drupal\Tests\picc_registration\Kernel;

use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_order\Entity\OrderItemType;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductType;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\commerce_stock_local\Entity\StockLocation;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Form\FormState;
use Drupal\Core\Lock\NullLockBackend;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\picc_registration\Plugin\WebformHandler\PiccRegistrationHandler;
use Drupal\picc_registration\Service\SessionAvailability;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests training groups: sprint sessions that share spots.
 *
 * A training group is a term with a spot limit. Every session that picks it
 * takes from the same spots, so full summer and 5 weeks can't oversell the
 * summer U12 coaches between them.
 */
#[Group('picc_registration')]
#[RunTestsInSeparateProcesses]
class TrainingGroupsTest extends OrderKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'commerce_cart',
    'commerce_stock',
    'commerce_stock_local',
    'commerce_stock_field',
    'datetime',
    'datetime_range',
    'taxonomy',
    'webform',
    'picc_registration',
  ];

  /**
   * {@inheritdoc}
   *
   * commerce_stock has no schema for its per-bundle service keys.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * The places service.
   */
  protected SessionAvailability $availability;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('commerce_stock_location_type');
    $this->installEntitySchema('commerce_stock_location');
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['commerce_stock', 'commerce_stock_local']);
    $this->installSchema('commerce_stock_local', [
      'commerce_stock_transaction_type',
      'commerce_stock_transaction',
      'commerce_stock_location_level',
    ]);
    $this->container->get('commerce_price.currency_importer')->import('CAD');
    $this->store->setDefaultCurrencyCode('CAD')->save();
    StockLocation::create(['name' => 'Main', 'status' => 1, 'type' => 'default'])->save();

    OrderItemType::create(['id' => 'activity_registration', 'label' => 'Activity registration', 'purchasableEntityType' => 'commerce_product_variation', 'orderType' => 'default'])->save();
    ProductVariationType::create(['id' => 'activity', 'label' => 'Activity', 'orderItemType' => 'activity_registration', 'generateTitle' => FALSE])->save();
    ProductType::create(['id' => 'activity', 'label' => 'Activity', 'variationTypes' => ['activity']])->save();
    $this->config('commerce_stock.service_manager')
      ->set('default_service_id', 'always_in_stock')
      ->set('commerce_product_variation_activity_service_id', 'local_stock')
      ->save();

    // The site's field settings, from config/sync.
    Vocabulary::create(['vid' => 'training_group', 'name' => 'Training groups'])->save();
    foreach ([
      'field.storage.taxonomy_term.field_spots',
      'field.field.taxonomy_term.training_group.field_spots',
      'field.storage.commerce_product_variation.field_training_groups',
      'field.field.commerce_product_variation.activity.field_training_groups',
    ] as $name) {
      $values = $this->syncConfig($name);
      unset($values['uuid'], $values['dependencies']);
      if ($values['field_name'] === 'field_training_groups' && isset($values['bundle'])) {
        // taxonomy_manager's selection plugin isn't installed here.
        $values['settings']['handler'] = 'default:taxonomy_term';
      }
      (isset($values['bundle']) ? FieldConfig::create($values) : FieldStorageConfig::create($values))->save();
    }
    FieldStorageConfig::create(['field_name' => 'field_capacity', 'entity_type' => 'commerce_product_variation', 'type' => 'commerce_stock_level'])->save();
    FieldConfig::create(['field_name' => 'field_capacity', 'entity_type' => 'commerce_product_variation', 'bundle' => 'activity', 'label' => 'Spots'])->save();

    $this->availability = $this->container->get('picc_registration.session_availability');
  }

  /**
   * Reads 1 file from config/sync.
   */
  protected function syncConfig(string $name, string $folder = ''): array {
    return Yaml::decode(file_get_contents(dirname($this->root) . '/config/sync/' . ($folder ? "$folder/" : '') . "$name.yml"));
  }

  /**
   * A training group.
   */
  protected function group(string $name, int $spots): TermInterface {
    $term = Term::create(['vid' => 'training_group', 'name' => $name, 'field_spots' => $spots]);
    $term->save();
    return $term;
  }

  /**
   * A sprint session in the given training groups.
   */
  protected function session(string $label, array $groups): ProductVariationInterface {
    $variation = ProductVariation::create([
      'type' => 'activity',
      'sku' => $this->randomMachineName(),
      'title' => $label,
      'status' => 1,
      'price' => new Price('1820', 'CAD'),
      'field_training_groups' => array_map(fn(TermInterface $term) => $term->id(), $groups),
    ]);
    $variation->save();
    Product::create(['type' => 'activity', 'title' => $label, 'stores' => [$this->store], 'variations' => [$variation]])->save();
    return $this->reloadEntity($variation);
  }

  /**
   * Registrations for a session in 1 order.
   */
  protected function order(ProductVariationInterface $variation, int $count, string $state = 'draft'): Order {
    $items = [];
    for ($i = 0; $i < $count; $i++) {
      $item = OrderItem::create(['type' => 'activity_registration', 'purchased_entity' => $variation, 'quantity' => 1, 'unit_price' => new Price('1820', 'CAD')]);
      $item->save();
      $items[] = $item;
    }
    $order = Order::create(['type' => 'default', 'store_id' => $this->store->id(), 'uid' => $this->createUser()->id(), 'state' => $state, 'cart' => $state === 'draft', 'order_items' => $items]);
    $order->save();
    return $order;
  }

  /**
   * Full summer and 5 weeks take from the same summer spots.
   */
  public function testSharedSpots(): void {
    $summer = $this->group('Summer 2027 U12', 5);
    $full = $this->session('Full summer U12', [$summer]);
    $five = $this->session('5 weeks U12', [$summer]);

    $this->assertTrue($this->availability->isTracked($full));
    $this->assertSame([(int) $summer->id()], $this->availability->groupIds($full));
    $this->assertSame(5, $this->availability->placesLeft($full));

    $this->order($full, 2, 'completed');
    $this->order($five, 1, 'completed');
    $this->assertSame(['limit' => 5, 'paid' => 3, 'held' => 0], $this->availability->groupCounts((int) $summer->id()));
    $this->assertSame(2, $this->availability->placesLeft($full), 'Both sessions count.');
    $this->assertSame(2, $this->availability->placesLeft($five));

    // An unpaid cart holds its spot, in either session.
    $this->order($five, 1);
    $this->assertSame(1, $this->availability->placesLeft($full));
    $this->assertSame(['status' => 'low', 'spots_remaining' => 1, 'held' => FALSE], $this->availability->status($full, 3));

    $cart = $this->order($full, 1);
    $this->assertSame(0, $this->availability->placesLeft($five));
    $this->assertSame(['status' => 'full', 'spots_remaining' => 0, 'held' => TRUE], $this->availability->status($five, 3), 'Full only because of carts.');

    // A canceled order frees its spot. A paid one doesn't.
    $cart->set('state', 'canceled')->save();
    $this->assertSame(1, $this->availability->placesLeft($five));

    // Admins change the limit on the group, and it shows at once.
    $summer->set('field_spots', 4)->save();
    $this->assertSame(0, $this->availability->placesLeft($full));
    $this->order($five, 1, 'completed');
    $this->assertSame(['status' => 'full', 'spots_remaining' => 0, 'held' => FALSE], $this->availability->status($full, 3), 'Paid out, not held.');
  }

  /**
   * A session in several groups has the lowest places among them.
   */
  public function testLowestGroup(): void {
    $fall = $this->group('Fall 2027 U12', 20);
    $winter = $this->group('Winter 2027 to 2028 U12', 2);
    $fall_session = $this->session('Fall U12', [$fall]);
    $year = $this->session('Full year U12', [$fall, $winter]);
    $winter_session = $this->session('Winter U12', [$winter]);

    $this->assertSame(2, $this->availability->placesLeft($year));
    $this->order($winter_session, 1, 'completed');
    $this->assertSame(1, $this->availability->placesLeft($year));
    $this->assertSame(20, $this->availability->placesLeft($fall_session));

    // Full year takes 1 spot in each of its groups.
    $this->order($year, 1, 'completed');
    $this->assertSame(19, $this->availability->placesLeft($fall_session));
    $this->assertSame(0, $this->availability->placesLeft($winter_session));
    $this->assertSame(0, $this->availability->placesLeft($year));

    // A group that's gone makes its sessions full, never open without a
    // limit.
    $gone = $this->group('Gone', 10);
    $orphan = $this->session('Orphan', [$gone]);
    $gone->delete();
    $orphan = $this->reloadEntity($orphan);
    $this->assertSame(0, $this->availability->placesLeft($orphan));
  }

  /**
   * Sessions without groups still use their stock, as before.
   */
  public function testStockSessionsUnchanged(): void {
    $camp = ProductVariation::create(['type' => 'activity', 'sku' => 'camp', 'title' => 'Canoe Kids', 'price' => new Price('325', 'CAD')]);
    $camp->save();
    $this->assertSame([], $this->availability->groupIds($camp));
    $this->assertSame(0, $this->availability->placesLeft($camp), 'No stock records: full, as before.');
    $this->assertSame('picc_registration_stock_' . $camp->id(), $this->availability->lockName($camp));
    $this->assertFalse((bool) $camp->get('commerce_stock_always_in_stock')->value);
  }

  /**
   * A session with groups turns its stock off, and back on without them.
   */
  public function testStockOffWithGroups(): void {
    $group = $this->group('Spring 2027 U12', 20);
    $session = $this->session('Spring U12', [$group]);
    $this->assertTrue((bool) $session->get('commerce_stock_always_in_stock')->value);
    $checker = $this->container->get('commerce_stock.service_manager')->getService($session)->getStockChecker();
    $this->assertTrue($checker->getIsAlwaysInStock($session), 'Stock enforcement never blocks it.');

    // Paying for it writes no stock transaction.
    $order = $this->order($session, 1);
    $order->set('cart', FALSE);
    $order->getState()->applyTransitionById('place');
    $order->save();
    $this->assertSame('completed', $order->getState()->getId());
    $this->assertSame(0, (int) $this->container->get('database')->select('commerce_stock_transaction')->countQuery()->execute()->fetchField());

    $session->set('field_training_groups', [])->save();
    $this->assertFalse((bool) $this->reloadEntity($session)->get('commerce_stock_always_in_stock')->value, 'Without groups, it counts stock again.');

    // A session never in a group keeps what it had.
    $plain = ProductVariation::create(['type' => 'activity', 'sku' => 'plain', 'title' => 'Plain', 'price' => new Price('1', 'CAD'), 'commerce_stock_always_in_stock' => TRUE]);
    $plain->save();
    $this->assertTrue((bool) $this->reloadEntity($plain)->get('commerce_stock_always_in_stock')->value);
  }

  /**
   * Every session with groups shares 1 lock, and the last spot goes once.
   */
  public function testSharedLock(): void {
    $summer = $this->group('Summer 2027 U12', 1);
    $full = $this->session('Full summer U12', [$summer]);
    $five = $this->session('5 weeks U12', [$summer]);
    $this->assertSame(SessionAvailability::GROUPS_LOCK, $this->availability->lockName($full));
    $this->assertSame(SessionAvailability::GROUPS_LOCK, $this->availability->lockName($five));

    // The handler takes the lock the service names.
    $lock = new class extends NullLockBackend {

      public array $names = [];

      public function acquire($name, $timeout = 30.0) {
        $this->names[] = $name;
        return TRUE;
      }

    };
    $this->container->set('lock', $lock);
    $handler = new class extends PiccRegistrationHandler {

      public function __construct() {}

      public function register($variation): void {
        $this->createCommerceOrderWithStockLock([1], 1, $variation);
      }

      public function check($variation, array $participants, $uid): void {
        $this->checkStockAvailability($variation, $participants, $uid);
      }

      protected function checkStockAvailability($variation, $participant_ids, $user_id) {
        parent::checkStockAvailability($variation, $participant_ids, $user_id);
      }

      protected function createCommerceOrder($participant_ids, $user_id, $variation) {
        return NULL;
      }

      protected function findDraftOrder($user_id) {
        return NULL;
      }

      protected function isInCompletedOrder($profile_id, $variation_id) {
        return FALSE;
      }

    };
    $handler->register($full);
    $handler->register($five);
    $this->assertSame([SessionAvailability::GROUPS_LOCK, SessionAvailability::GROUPS_LOCK], $lock->names);

    // The last spot, taken through 1 session, closes the other.
    $this->order($full, 1);
    try {
      $handler->check($five, [2], 2);
      $this->fail('The last spot sold twice.');
    }
    catch (\Exception $e) {
      $this->assertStringContainsString('at capacity', $e->getMessage());
    }
  }

  /**
   * A busy lock makes a family wait their turn, not fail after 1 retry.
   */
  public function testLockWaits(): void {
    $summer = $this->group('Summer 2027 U12', 5);
    $full = $this->session('Full summer U12', [$summer]);
    $lock = new class extends NullLockBackend {

      public int $refusals = 3;

      public int $waits = 0;

      public function acquire($name, $timeout = 30.0) {
        return $this->refusals-- <= 0;
      }

      public function wait($name, $delay = 30) {
        $this->waits++;
        return FALSE;
      }

    };
    $this->container->set('lock', $lock);
    $handler = new class extends PiccRegistrationHandler {

      public function __construct() {}

      public int $seconds = 25;

      public function register($variation): void {
        $this->createCommerceOrderWithStockLock([1], 1, $variation);
      }

      protected function lockWaitSeconds(): int {
        return $this->seconds;
      }

      protected function checkStockAvailability($variation, $participant_ids, $user_id) {}

      protected function createCommerceOrder($participant_ids, $user_id, $variation) {
        return NULL;
      }

    };
    $handler->register($full);
    $this->assertSame(3, $lock->waits, 'It waited 3 times, then got the lock.');

    // Past the deadline, the family gets the busy message.
    $lock->refusals = 1000;
    $handler->seconds = 0;
    try {
      $handler->register($full);
      $this->fail('No busy message.');
    }
    catch (\Exception $e) {
      $this->assertStringContainsString('busy', $e->getMessage());
    }
  }

  /**
   * A registration or a new limit clears the cards of the whole group.
   */
  public function testCardsClearForTheGroup(): void {
    $summer = $this->group('Summer 2027 U12', 5);
    $other = $this->group('Summer 2027 U14', 5);
    $full = $this->session('Full summer U12', [$summer]);
    $five = $this->session('5 weeks U12', [$summer]);
    $u14 = $this->session('Full summer U14', [$other]);
    $this->assertEqualsCanonicalizing([(int) $full->id(), (int) $five->id()], $this->availability->sessionIds([(int) $summer->id()]));

    $checksums = $this->container->get('cache_tags.invalidator.checksum');
    $tag = fn($session) => ['commerce_product_variation:' . $session->id()];
    $before = [$checksums->getCurrentChecksum($tag($five)), $checksums->getCurrentChecksum($tag($u14))];
    $this->order($full, 1);
    $this->assertNotSame($before[0], $checksums->getCurrentChecksum($tag($five)), 'A cart in full summer clears the 5-week card.');
    $this->assertSame($before[1], $checksums->getCurrentChecksum($tag($u14)), 'Another group is left alone.');

    $before = $checksums->getCurrentChecksum($tag($full));
    $summer->set('field_spots', 6)->save();
    $this->assertNotSame($before, $checksums->getCurrentChecksum($tag($full)), 'A new limit clears the cards.');
  }

  /**
   * New groups on a session, or a deleted group, clear the cards around it.
   */
  public function testCardsClearWhenGroupsChange(): void {
    $u12 = $this->group('Summer 2027 U12', 5);
    $u14 = $this->group('Summer 2027 U14', 5);
    $u16 = $this->group('Summer 2027 U16', 5);
    $moving = $this->session('Full summer U12', [$u12]);
    $stays = $this->session('5 weeks U12', [$u12]);
    $joined = $this->session('Full summer U14', [$u14]);
    $apart = $this->session('Full summer U16', [$u16]);

    $checksums = $this->container->get('cache_tags.invalidator.checksum');
    $sum = fn($session) => $checksums->getCurrentChecksum(['commerce_product_variation:' . $session->id()]);
    $before = [$sum($stays), $sum($joined), $sum($apart)];
    $moving->set('field_training_groups', [$u14->id()])->save();
    $this->assertNotSame($before[0], $sum($stays), 'The old group gets a spot back, so its cards clear.');
    $this->assertNotSame($before[1], $sum($joined), 'The new group loses a spot, so its cards clear.');
    $this->assertSame($before[2], $sum($apart), 'Another group is left alone.');

    $before = $sum($apart);
    $u16->delete();
    $this->assertNotSame($before, $sum($apart), 'A deleted group makes its sessions full, so their cards clear.');
  }

  /**
   * A session with registrations can't lose a group.
   */
  public function testGroupRemovalRefused(): void {
    require_once $this->root . '/modules/custom/picc_registration/picc_registration.module';
    $u12 = $this->group('Summer 2027 U12', 20);
    $u14 = $this->group('Summer 2027 U14', 20);
    $session = $this->session('Full summer U12', [$u12, $u14]);
    $only_u12 = [['target_id' => $u12->id()]];
    $both = [['target_id' => $u12->id()], ['target_id' => $u14->id()]];

    $this->assertSame([], _picc_registration_training_groups_removed($session, $only_u12), 'No registrations: groups can change.');

    $cart = $this->order($session, 1);
    $this->assertSame([(int) $u14->id()], _picc_registration_training_groups_removed($session, $only_u12), 'A cart holds a spot, so its group stays.');
    $this->assertSame([], _picc_registration_training_groups_removed($session, $both), 'Keeping every group is fine.');
    $u16 = $this->group('Summer 2027 U16', 20);
    $this->assertSame([], _picc_registration_training_groups_removed($session, array_merge($both, [['target_id' => $u16->id()]])), 'Adding a group is fine.');

    $cart->set('state', 'canceled')->save();
    $this->assertSame([], _picc_registration_training_groups_removed($session, $only_u12), 'A canceled order holds nothing.');

    $paid = $this->order($session, 1, 'completed');
    $form_state = new FormState();
    $form_state->setFormObject($this->container->get('entity_type.manager')->getFormObject('commerce_product_variation', 'edit')->setEntity($session));
    $form_state->setValue('field_training_groups', $only_u12);
    $form = [];
    _picc_registration_training_groups_validate($form, $form_state);
    $this->assertStringContainsString('training groups can’t be removed', (string) ($form_state->getErrors()['field_training_groups'] ?? ''));
    $this->assertSame(1, $this->availability->registrationCount($session));
    $this->assertSame(0, $this->availability->registrationCount($this->session('Empty', [$u12])));
    $this->assertNotNull($paid);
  }

  /**
   * A session in the Trash still takes spots from its group.
   */
  public function testTrashedSessionCounts(): void {
    $this->enableModules(['trash']);
    $this->installConfig(['trash']);
    $this->config('trash.settings')->set('enabled_entity_types', ['commerce_product_variation' => []])->save();
    $this->container->get('kernel')->rebuildContainer();
    $this->assertTrue($this->container->get('trash.manager')->isEntityTypeEnabled('commerce_product_variation'));
    $availability = $this->container->get('picc_registration.session_availability');

    $summer = $this->group('Summer 2027 U12', 3);
    $old = $this->session('Old U12', [$summer]);
    $open = $this->session('Full summer U12', [$summer]);
    $this->order($old, 2, 'completed');
    $this->assertSame(1, $availability->placesLeft($open));

    $this->container->get('entity_type.manager')->getStorage('commerce_product_variation')->load($old->id())->delete();
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('commerce_product_variation')->load($old->id()), 'The session is in the Trash.');
    $this->assertSame(1, $availability->placesLeft($this->reloadEntity($open)), 'Its 2 registrations still count.');
  }

  /**
   * The lock lasts longer than a family waits for it.
   */
  public function testLockTimeouts(): void {
    $summer = $this->group('Summer 2027 U12', 5);
    $session = $this->session('Full summer U12', [$summer]);
    $lock = new class extends NullLockBackend {

      public array $timeouts = [];

      public function acquire($name, $timeout = 30.0) {
        $this->timeouts[] = $timeout;
        return TRUE;
      }

    };
    $this->container->set('lock', $lock);
    $handler = new class extends PiccRegistrationHandler {

      public function __construct() {}

      public function register($variation): int {
        $this->createCommerceOrderWithStockLock([1], 1, $variation);
        return $this->lockWaitSeconds();
      }

      protected function checkStockAvailability($variation, $participant_ids, $user_id) {}

      protected function createCommerceOrder($participant_ids, $user_id, $variation) {
        return NULL;
      }

    };
    $this->assertSame(10, $handler->register($session));
    $this->assertSame([30.0], $lock->timeouts);
    $this->assertGreaterThan(PiccRegistrationHandler::LOCK_WAIT_SECONDS, PiccRegistrationHandler::LOCK_TIMEOUT);
  }

  /**
   * A session with groups is listed on its program page.
   *
   * picc_ext hides sessions that were never stocked and never registered
   * against. A session with groups never has stock, so without its own rule
   * the new summer U16 and 5-week sessions were missing from the list.
   */
  public function testListedWithoutStock(): void {
    require_once $this->root . '/modules/custom/picc_ext/picc_ext.module';
    $summer = $this->group('Summer 2027 U16', 15);
    $grouped = $this->session('Summer sprint U16', [$summer]);
    $unstocked = $this->session('Never stocked', []);

    $database = $this->container->get('database');
    $query = $database->select('commerce_product_variation_field_data', 'v')->fields('v', ['variation_id']);
    $query->condition(picc_ext_visible_sessions_condition($database, 'v'));
    $listed = array_map('intval', $query->execute()->fetchCol());

    $this->assertContains((int) $grouped->id(), $listed, 'A session with groups is listed.');
    $this->assertNotContains((int) $unstocked->id(), $listed, 'A session with no stock, no groups and no registrations stays hidden.');
    $this->assertSame([(int) $grouped->id()], array_map('intval', $this->availability->groupedSessionsQuery()->execute()->fetchCol()));
  }

  /**
   * The stock field hides once a group is picked.
   */
  public function testStockFieldHidden(): void {
    $a = $this->group('Summer 2027 U12', 20);
    $b = $this->group('Summer 2027 U14', 20);
    $this->container->get('entity_display.repository')->getFormDisplay('commerce_product_variation', 'activity')
      ->setComponent('field_training_groups', ['type' => 'options_buttons'])
      ->setComponent('field_capacity', ['type' => 'commerce_stock_level_simple_transaction'])
      ->save();
    $session = ProductVariation::create(['type' => 'activity', 'sku' => 'x', 'title' => 'X', 'price' => new Price('1', 'CAD')]);
    $form = $this->container->get('entity.form_builder')->getForm($session, 'add');

    $this->assertSame([
      [':input[name="field_training_groups[' . $a->id() . ']"]' => ['checked' => TRUE]],
      'or',
      [':input[name="field_training_groups[' . $b->id() . ']"]' => ['checked' => TRUE]],
    ], $form['field_capacity']['#states']['invisible']);
    $this->assertContains('_picc_registration_training_groups_validate', $form['#validate'], 'The form checks groups before it saves.');
  }

  /**
   * The field and its French labels are in config/sync.
   */
  public function testConfig(): void {
    $storage = $this->syncConfig('field.storage.commerce_product_variation.field_training_groups');
    $this->assertSame(-1, $storage['cardinality']);
    $this->assertSame('taxonomy_term', $storage['settings']['target_type']);
    $field = $this->syncConfig('field.field.commerce_product_variation.activity.field_training_groups');
    $this->assertSame(['training_group' => 'training_group'], $field['settings']['handler_settings']['target_bundles']);
    $this->assertSame('Training groups', $field['label']);
    $this->assertSame('Groupes d’entraînement', $this->syncConfig('field.field.commerce_product_variation.activity.field_training_groups', 'language/fr')['label']);
    $this->assertSame('Groupes d’entraînement', $this->syncConfig('taxonomy.vocabulary.training_group', 'language/fr')['name']);
    $this->assertSame('Places', $this->syncConfig('field.field.taxonomy_term.training_group.field_spots', 'language/fr')['label']);
    $this->assertContains('edit terms in training_group', $this->syncConfig('user.role.commerce_manager')['permissions']);

    // Nobody reads "pool": it sounds like a swimming pool.
    foreach (['field.field.commerce_product_variation.activity.field_training_groups', 'field.field.taxonomy_term.training_group.field_spots', 'taxonomy.vocabulary.training_group'] as $name) {
      $this->assertStringNotContainsStringIgnoringCase('pool', file_get_contents(dirname($this->root) . "/config/sync/$name.yml"));
    }
  }

}
