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
use Drupal\commerce_stock\StockTransactionsInterface;
use Drupal\commerce_stock_local\Entity\StockLocation;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\picc_registration\Plugin\WebformHandler\PiccRegistrationHandler;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests places left, and the check before a registration form opens.
 *
 * The session cards, the form check and the handlers' submit checks all use
 * picc_registration.session_availability, so a card can't say "Register"
 * for a session the form would refuse.
 */
#[Group('picc_registration')]
#[RunTestsInSeparateProcesses]
class SessionAvailabilityTest extends OrderKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'commerce_cart',
    'commerce_stock',
    'commerce_stock_local',
    'datetime',
    'datetime_range',
    'webform',
    'picc_registration',
  ];

  /**
   * {@inheritdoc}
   *
   * The site picks a stock service per variation bundle with keys like
   * commerce_product_variation_activity_service_id, as commerce_stock's own
   * settings form saves them. commerce_stock has no schema for those keys.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * The stock location.
   */
  protected StockLocation $location;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('commerce_stock_location_type');
    $this->installEntitySchema('commerce_stock_location');
    $this->installEntitySchema('webform_submission');
    $this->installConfig(['commerce_stock', 'commerce_stock_local']);
    $this->installSchema('commerce_stock_local', [
      'commerce_stock_transaction_type',
      'commerce_stock_transaction',
      'commerce_stock_location_level',
    ]);
    $this->installSchema('webform', ['webform']);

    // The club charges in Canadian dollars.
    $this->container->get('commerce_price.currency_importer')->import('CAD');
    $this->store->setDefaultCurrencyCode('CAD')->save();

    $this->location = StockLocation::create(['name' => 'Main', 'status' => 1, 'type' => 'default']);
    $this->location->save();

    OrderItemType::create(['id' => 'activity_registration', 'label' => 'Activity registration', 'purchasableEntityType' => 'commerce_product_variation', 'orderType' => 'default'])->save();
    // Registrations name the child. Profiles aren't needed here, so the
    // field points at accounts.
    FieldStorageConfig::create(['field_name' => 'field_participant', 'entity_type' => 'commerce_order_item', 'type' => 'entity_reference', 'settings' => ['target_type' => 'user']])->save();
    FieldConfig::create(['field_name' => 'field_participant', 'entity_type' => 'commerce_order_item', 'bundle' => 'activity_registration', 'label' => 'Participant'])->save();
    ProductVariationType::create(['id' => 'activity', 'label' => 'Activity', 'orderItemType' => 'activity_registration', 'generateTitle' => FALSE])->save();
    ProductType::create(['id' => 'activity', 'label' => 'Activity', 'variationTypes' => ['activity']])->save();
    FieldStorageConfig::create(['field_name' => 'field_date_range', 'entity_type' => 'commerce_product_variation', 'type' => 'daterange', 'settings' => ['datetime_type' => 'date']])->save();
    FieldConfig::create(['field_name' => 'field_date_range', 'entity_type' => 'commerce_product_variation', 'bundle' => 'activity', 'label' => 'Dates'])->save();
    FieldStorageConfig::create(['field_name' => 'field_registration_opens', 'entity_type' => 'commerce_product', 'type' => 'datetime', 'settings' => ['datetime_type' => 'datetime']])->save();
    FieldConfig::create(['field_name' => 'field_registration_opens', 'entity_type' => 'commerce_product', 'bundle' => 'activity', 'label' => 'Registration opens'])->save();

    // Sessions count places. Everything else is always in stock, as on the site.
    $this->config('commerce_stock.service_manager')
      ->set('default_service_id', 'always_in_stock')
      ->set('commerce_product_variation_activity_service_id', 'local_stock')
      ->save();

    // The registration form, with just the handler.
    Webform::create(['id' => 'program_registration', 'title' => 'Register for a program'])->save();
  }

  /**
   * A session in a program, starting in 30 days.
   */
  protected function session(string $program = 'Canoe Kids', ?string $opens = NULL): ProductVariationInterface {
    $start = date('Y-m-d', strtotime('+30 days'));
    $end = date('Y-m-d', strtotime('+34 days'));
    $variation = ProductVariation::create([
      'type' => 'activity',
      'sku' => $this->randomMachineName(),
      'title' => "$program Week 1, July 5 - July 9",
      'status' => 1,
      'price' => new Price('325', 'CAD'),
      'field_date_range' => ['value' => $start, 'end_value' => $end],
    ]);
    $variation->save();
    Product::create([
      'type' => 'activity',
      'title' => $program,
      'stores' => [$this->store],
      'variations' => [$variation],
      'field_registration_opens' => $opens,
    ])->save();
    return $this->reloadEntity($variation);
  }

  /**
   * Adds places to a session.
   */
  protected function addPlaces(ProductVariationInterface $variation, int $places): void {
    $this->container->get('commerce_stock.local_stock_updater')->createTransaction($variation, $this->location->id(), '', $places, 0, 'CAD', StockTransactionsInterface::STOCK_IN, []);
  }

  /**
   * Puts registrations for a session in a family's cart, or a placed order.
   */
  protected function cart(ProductVariationInterface $variation, int $uid, int $count, string $state = 'draft', array $children = []): Order {
    $items = [];
    for ($i = 0; $i < $count; $i++) {
      $item = OrderItem::create(['type' => 'activity_registration', 'purchased_entity' => $variation, 'quantity' => 1, 'unit_price' => new Price('325', 'CAD'), 'field_participant' => $children[$i] ?? NULL]);
      $item->save();
      $items[] = $item;
    }
    $order = Order::create(['type' => 'default', 'store_id' => $this->store->id(), 'uid' => $uid, 'state' => $state, 'cart' => $state === 'draft', 'order_items' => $items]);
    $order->save();
    return $order;
  }

  /**
   * Places left counts committed stock and other families' carts.
   */
  public function testPlacesLeft(): void {
    $availability = $this->container->get('picc_registration.session_availability');
    $session = $this->session();
    $family = (int) $this->createUser()->id();
    $other = (int) $this->createUser()->id();

    $this->assertSame(0, $availability->placesLeft($session), 'No stock records: full, not open.');
    $this->assertSame(['status' => 'full', 'spots_remaining' => 0, 'held' => FALSE], $availability->status($session, 3));

    $this->addPlaces($session, 5);
    $this->assertSame(5, $availability->placesLeft($session));
    $this->assertSame('available', $availability->status($session, 3)['status']);

    $this->cart($session, $other, 2);
    $this->assertSame(3, $availability->placesLeft($session), 'Places in a cart are taken.');
    $this->assertSame(['status' => 'low', 'spots_remaining' => 3, 'held' => FALSE], $availability->status($session, 3));
    $this->assertSame(2, $availability->heldByAccount($session, $other));
    $this->assertSame(0, $availability->heldByAccount($session, $family));

    $this->cart($session, $family, 3);
    $this->assertSame(0, $availability->placesLeft($session), 'A family\'s own cart counts too.');
    $this->assertSame(['status' => 'full', 'spots_remaining' => 0, 'held' => TRUE], $availability->status($session, 3), 'Full only because of carts.');

    // A placed order isn't a cart, so it isn't counted as held. Its places
    // come off the stock when it's placed.
    $this->cart($session, $family, 1, 'completed');
    $this->assertSame(5, $availability->heldInCarts((int) $session->id(), 'activity_registration'));
    $this->assertSame(3, $availability->heldByAccount($session, $family));

    $untracked = ProductVariation::create(['type' => 'default', 'sku' => 'gift', 'title' => 'Gift', 'price' => new Price('10', 'CAD')]);
    $untracked->save();
    $this->assertNull($availability->placesLeft($untracked), 'Always in stock: places aren\'t counted.');
    $this->assertSame('available', $availability->status($untracked, 3)['status']);
  }

  /**
   * A family can't add a second child to the last place in their own cart.
   *
   * Stock only moves when an order is placed, so without this both children
   * would pass checkout and the session would be oversold.
   */
  public function testLastPlaceInOwnCart(): void {
    $session = $this->session();
    $this->addPlaces($session, 1);
    $family = $this->createUser();
    $child_a = (int) $this->createUser()->id();
    $child_b = (int) $this->createUser()->id();
    $cart = $this->cart($session, (int) $family->id(), 1, 'draft', [$child_a]);

    // The handler's submit check, with the family's cart and no placed orders.
    $handler = new class($cart) extends PiccRegistrationHandler {

      public function __construct(protected $cart) {}

      public function check($variation, array $participants, $uid): void {
        $this->checkStockAvailability($variation, $participants, $uid);
      }

      protected function findDraftOrder($user_id) {
        return $this->cart;
      }

      protected function isInCompletedOrder($profile_id, $variation_id) {
        return FALSE;
      }

    };

    try {
      $handler->check($session, [$child_b], (int) $family->id());
      $this->fail('A second child was added to the last place.');
    }
    catch (\Exception $e) {
      $this->assertStringContainsString('at capacity', $e->getMessage());
    }

    // Sending the same child again isn't a new place, so it passes.
    $handler->check($session, [$child_a], (int) $family->id());

    // The form says why it won't open, and where to go.
    $this->container->get('current_user')->setAccount($family);
    $form = $this->openForm((string) $session->id());
    $this->assertFalse($this->isOpen($form));
    $this->assertStringStartsWith('Your cart holds the last place in this session.', $this->closedMessage($form));
    $this->assertArrayNotHasKey('change', $form['booking_summary'], 'No second link to the same page.');
  }

  /**
   * Opens the registration form for a session, as the handler builds it.
   */
  protected function openForm(?string $variation_id): array {
    $request = Request::create('/form/program-registration', 'GET', $variation_id === NULL ? [] : ['variation' => $variation_id]);
    $request->setSession($this->container->get('session'));
    $this->container->get('request_stack')->push($request);
    $handler = $this->container->get('plugin.manager.webform.handler')->createInstance('picc_registration_handler');
    $form = [
      'elements' => [
        'participants' => ['#type' => 'checkboxes'],
        'waiver_agreement' => ['#type' => 'checkbox'],
      ],
      'actions' => ['submit' => ['#type' => 'submit']],
    ];
    $submission = WebformSubmission::create(['webform_id' => 'program_registration']);
    $handler->alterForm($form, new FormState(), $submission);
    $this->container->get('request_stack')->pop();
    return $form;
  }

  /**
   * Whether the form can be filled in and sent.
   */
  protected function isOpen(array $form): bool {
    return ($form['elements']['participants']['#access'] ?? TRUE) && ($form['actions']['#access'] ?? TRUE);
  }

  /**
   * The text of the "can't book" message.
   */
  protected function closedMessage(array $form): string {
    return isset($form['booking_closed']) ? strip_tags((string) $form['booking_closed']['message']['#value']) : '';
  }

  /**
   * The form says what's being booked, and stops before it's filled in.
   */
  public function testFormCheck(): void {
    $family = $this->createUser();
    $this->container->get('current_user')->setAccount($family);

    $open = $this->session('Canoe Kids');
    $this->addPlaces($open, 4);
    $form = $this->openForm((string) $open->id());
    $this->assertTrue($this->isOpen($form));
    $this->assertStringContainsString('Canoe Kids', (string) $form['booking_summary']['heading']['#value']);
    $details = implode(' ', array_map(fn($item) => strip_tags((string) $item['#markup']), $form['booking_summary']['details']['#items']));
    $this->assertStringContainsString('Session: Week 1, July 5 - July 9', $details, 'The program name isn\'t repeated.');
    $this->assertMatchesRegularExpression('/\\$325\\.00 per person/', $details);

    $full = $this->session('Regatta Ready');
    $this->addPlaces($full, 1);
    $this->cart($full, (int) $this->createUser()->id(), 1);
    $form = $this->openForm((string) $full->id());
    $this->assertFalse($this->isOpen($form), 'A full session can\'t be filled in.');
    $this->assertSame('This session is full. Go back and choose another session.', $this->closedMessage($form));
    $this->assertArrayHasKey('booking_summary', $form, 'The family still sees which session it was.');

    $later = $this->session('Summer sprint', gmdate('Y-m-d\TH:i:s', strtotime('+10 days')));
    $this->addPlaces($later, 10);
    $form = $this->openForm((string) $later->id());
    $this->assertFalse($this->isOpen($form), 'Not open yet: no form to fill in.');
    $this->assertStringStartsWith('Registration for this program opens on ', $this->closedMessage($form));

    foreach (['999999', 'abc', NULL] as $bad) {
      $form = $this->openForm($bad);
      $this->assertFalse($this->isOpen($form));
      $this->assertStringStartsWith('We couldn’t find that session.', $this->closedMessage($form));
    }

    $open->setUnpublished()->save();
    $this->assertFalse($this->isOpen($this->openForm((string) $open->id())), 'An unpublished session can\'t be booked.');
  }

}
