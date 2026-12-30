<?php

namespace Drupal\Tests\picc_notices\Kernel;

use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_order\Entity\OrderItemType;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductType;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\picc_notices_test\RecordingMailer;
use Drupal\profile\Entity\Profile;
use Drupal\profile\Entity\ProfileType;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;
use Drupal\user\UserInterface;

/**
 * Sets up programs, sessions and families the way the site has them.
 *
 * The fields are created here with the same names and types as config/sync,
 * so the tests don't depend on the rest of the site's config.
 */
abstract class NoticesKernelTestBase extends OrderKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'datetime',
    'datetime_range',
    'filter',
    'text',
    'profile',
    'views',
    'webform',
    'picc_notices',
    'picc_notices_test',
  ];

  /**
   * Today in the club's time zone, Y-m-d.
   */
  protected string $today;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // Record notice emails instead of sending them.
    $container->register('picc_notices.mailer', RecordingMailer::class);
    // Kernel tests use a lock that always succeeds. The sender's lock is
    // tested, so use the real one.
    $container->register('lock', \Drupal\Core\Lock\DatabaseLockBackend::class)
      ->addArgument(new \Symfony\Component\DependencyInjection\Reference('database'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The club charges in Canadian dollars.
    $this->container->get('commerce_price.currency_importer')->import('CAD');
    $this->store->setDefaultCurrencyCode('CAD')->save();
    $this->installEntitySchema('profile');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('picc_notices', ['picc_notices_recipient', 'picc_notices_mail_log']);
    $this->installConfig(['filter', 'picc_notices']);
    $this->config('system.date')->set('timezone.default', 'America/Toronto')->save();
    FilterFormat::create(['format' => 'basic_html', 'name' => 'Basic HTML', 'filters' => []])->save();

    ProfileType::create(['id' => 'participant', 'label' => 'Participant'])->save();
    OrderItemType::create(['id' => 'activity_registration', 'label' => 'Activity registration', 'purchasableEntityType' => 'commerce_product_variation', 'orderType' => 'default'])->save();
    ProductVariationType::create(['id' => 'activity', 'label' => 'Activity', 'orderItemType' => 'activity_registration', 'generateTitle' => FALSE])->save();
    ProductVariationType::create(['id' => 'swim_test_slot', 'label' => 'Swim test slot', 'orderItemType' => 'activity_registration', 'generateTitle' => FALSE])->save();
    ProductType::create(['id' => 'activity', 'label' => 'Activity', 'variationTypes' => ['activity', 'swim_test_slot']])->save();

    $this->addField('commerce_order_item', 'activity_registration', 'field_participant', 'entity_reference', ['target_type' => 'profile']);
    $this->addField('commerce_product_variation', 'activity', 'field_date_range', 'daterange', ['datetime_type' => 'date']);
    $this->addField('commerce_product_variation', 'swim_test_slot', 'field_date', 'datetime', ['datetime_type' => 'date']);
    $this->addField('commerce_product', 'activity', 'field_location', 'text_long');
    $this->addField('commerce_product', 'activity', 'field_welcome_enabled', 'boolean');
    $this->addField('commerce_product', 'activity', 'field_welcome_days', 'integer');
    $this->addField('commerce_product', 'activity', 'field_welcome_subject', 'string');
    $this->addField('commerce_product', 'activity', 'field_welcome_body', 'text_long');

    // User 1 bypasses access checks, so use it up first.
    $this->createUser();
    $this->today = (new \DateTimeImmutable('now', new \DateTimeZone('America/Toronto')))->format('Y-m-d');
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
   * Returns the recording mailer.
   */
  protected function mailer(): RecordingMailer {
    return $this->container->get('picc_notices.mailer');
  }

  /**
   * A date this many days from today.
   */
  protected function day(int $offset): string {
    return (new \DateTimeImmutable($this->today))->modify(($offset >= 0 ? '+' : '') . $offset . ' days')->format('Y-m-d');
  }

  /**
   * Creates a program, with an optional welcome email.
   */
  protected function createProgram(string $title, bool $welcome = FALSE, int $days = 7): ProductInterface {
    $product = Product::create([
      'type' => 'activity',
      'title' => $title,
      'stores' => [$this->store],
      'field_location' => [['value' => '<p>Beach 2</p>', 'format' => 'basic_html']],
      'field_welcome_enabled' => (int) $welcome,
      'field_welcome_days' => $days,
      'field_welcome_subject' => '{program} starts {start_date}',
      'field_welcome_body' => [['value' => '<p>Welcome {children}. Meet at {location}.</p>', 'format' => 'basic_html']],
    ]);
    $product->save();
    return $product;
  }

  /**
   * Creates a paddling session from $start to $end days from today.
   */
  protected function createSession(ProductInterface $product, int $start, int $end): ProductVariationInterface {
    $variation = ProductVariation::create([
      'type' => 'activity',
      'sku' => $this->randomMachineName(),
      'title' => $product->label() . ' ' . $this->day($start),
      'price' => new Price('100', 'CAD'),
      'status' => TRUE,
      'field_date_range' => ['value' => $this->day($start), 'end_value' => $this->day($end)],
    ]);
    $variation->save();
    $product->addVariation($variation)->save();
    return $this->reloadEntity($variation);
  }

  /**
   * Creates a swim test slot $offset days from today.
   */
  protected function createSwimSlot(ProductInterface $product, int $offset): ProductVariationInterface {
    $variation = ProductVariation::create([
      'type' => 'swim_test_slot',
      'sku' => $this->randomMachineName(),
      'title' => 'Swim test ' . $this->day($offset),
      'price' => new Price('0', 'CAD'),
      'status' => TRUE,
      'field_date' => $this->day($offset),
    ]);
    $variation->save();
    $product->addVariation($variation)->save();
    return $this->reloadEntity($variation);
  }

  /**
   * Creates a family account.
   */
  protected function createFamily(string $mail, string $langcode = 'en', bool $active = TRUE): UserInterface {
    return $this->createUser([], NULL, FALSE, ['mail' => $mail, 'preferred_langcode' => $langcode, 'status' => (int) $active]);
  }

  /**
   * Registers children in a session, in one order.
   *
   * @return \Drupal\commerce_order\Entity\OrderInterface
   *   The order.
   */
  protected function registerChild(UserInterface $family, ProductVariationInterface $session, int $children = 1, string $state = 'completed'): OrderInterface {
    $items = [];
    for ($i = 0; $i < $children; $i++) {
      $profile = Profile::create(['type' => 'participant', 'uid' => $family->id()]);
      $profile->save();
      $item = OrderItem::create([
        'type' => 'activity_registration',
        'purchased_entity' => $session,
        'quantity' => 1,
        'unit_price' => new Price('100', 'CAD'),
        'field_participant' => $profile->id(),
      ]);
      $item->save();
      $items[] = $item;
    }
    $order = Order::create([
      'type' => 'default',
      'store_id' => $this->store->id(),
      'uid' => $family->id(),
      'mail' => $family->getEmail(),
      'state' => $state,
      'order_items' => $items,
    ]);
    $order->save();
    return $order;
  }

  /**
   * Counts send records by status.
   */
  protected function counts(string $kind, ?int $sid = NULL): array {
    return array_filter($this->container->get('picc_notices.store')->counts($kind, $sid));
  }

}
