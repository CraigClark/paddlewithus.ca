<?php

namespace Drupal\Tests\daisyui_ext\Kernel;

use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Language\Language;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the theme's accessibility and cart preprocess fixes (UX review).
 *
 * - The media image field has no hidden "Image" label, so a link card's
 *   text doesn't start with "Image".
 * - The phone drawer's menu block has its own name ("Menu"), apart from the
 *   desktop "Main navigation".
 * - On the cart, Checkout is the primary button and "Register for more
 *   activities" is an outline button.
 * - "Get club news by email" on activity pages goes to the sign-up page
 *   (node 156), with Camps ticked on summer camp products (term 107).
 * - A full session card says "Full for now", with a line about carts, when
 *   the last places are only held in carts not checked out yet.
 * - Before registration opens, the program page lists the sessions read-only:
 *   each card says "Opens @date" where the register button goes. Its cache
 *   carries the product's tags and ends at the opening time.
 * - Session cards show the title's description and dates, without the
 *   program name. On a French page, a session with no French version gets
 *   French dates.
 * - Before registration opens, the swim test page says its times come after
 *   camp registration opens, until times are posted.
 * - With no sessions, the program page says "No sessions are open right now".
 * - Program pages show the family discounts most sessions share once, above
 *   the sessions. A session with other discounts, or none, says so.
 * - Program groups on /program are named in the page's language, also when
 *   the group's first program isn't translated.
 * - Single form fields are wrapped in a div. Only groups (radios,
 *   checkboxes) get a fieldset, with a legend.
 * - Family member form: the birth date input is named after the field, each
 *   pickup legend names its contact, and vertical tabs have no "Vertical
 *   Tabs" label.
 */
#[Group('daisyui_ext')]
#[RunTestsInSeparateProcesses]
class DaisyuiExtPreprocessTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'views', 'twig_tweak', 'node'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once $this->root . '/themes/custom/daisyui_ext/daisyui_ext.theme';
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
  }

  /**
   * Pages this theme renders get body.picc-site, for site-only CSS.
   */
  public function testHtmlClass(): void {
    $variables = ['attributes' => ['class' => ['existing']]];
    daisyui_ext_preprocess_html($variables);
    $this->assertSame(['existing', 'picc-site'], $variables['attributes']['class']);
  }

  /**
   * The media image label is hidden, other fields still get their changes.
   */
  public function testPreprocessField(): void {
    $variables = [
      'element' => [
        '#entity_type' => 'media',
        '#bundle' => 'image',
        '#field_name' => 'field_media_image',
      ],
      'label_hidden' => FALSE,
      'label_display' => 'visually_hidden',
    ];
    daisyui_ext_preprocess_field($variables);
    $this->assertTrue($variables['label_hidden']);
    $this->assertSame('hidden', $variables['label_display']);

    // The early return must not swallow other fields.
    $variables = [
      'element' => [
        '#entity_type' => 'node',
        '#bundle' => 'page',
        '#field_name' => 'field_coach_lang',
      ],
      'attributes' => ['class' => []],
    ];
    daisyui_ext_preprocess_field($variables);
    $this->assertContains('prose', $variables['attributes']['class']);
    $this->assertArrayNotHasKey('label_hidden', $variables);
  }

  /**
   * Only the phone drawer's menu block is renamed.
   */
  public function testPreprocessBlock(): void {
    $variables = [
      'elements' => ['#id' => 'daisyui_ext_main_menu'],
      'label' => 'Main navigation',
      'configuration' => ['label' => 'Main navigation'],
    ];
    daisyui_ext_preprocess_block($variables);
    $this->assertSame('Menu', (string) $variables['label']);
    $this->assertSame('Menu', (string) $variables['configuration']['label']);

    $variables = [
      'elements' => ['#id' => 'daisyui_ext_mainnavigation'],
      'label' => 'Main navigation',
      'configuration' => ['label' => 'Main navigation'],
    ];
    daisyui_ext_preprocess_block($variables);
    $this->assertSame('Main navigation', $variables['label']);
    $this->assertSame('Main navigation', $variables['configuration']['label']);
  }

  /**
   * Checkout is the primary button, the register link is an outline button.
   */
  public function testCartFormAlter(): void {
    $form = [
      'actions' => [
        'register_more' => [
          '#type' => 'link',
          '#attributes' => ['class' => ['btn', 'my-3', 'btn-secondary']],
        ],
        'checkout' => [
          '#type' => 'submit',
          '#attributes' => ['class' => ['button']],
        ],
      ],
    ];
    $form_state = new FormState();
    daisyui_ext_form_views_form_commerce_cart_form_default_alter($form, $form_state, 'views_form_commerce_cart_form_default_1');
    $this->assertSame(['btn', 'btn-outline', 'btn-primary', 'my-3'], $form['actions']['register_more']['#attributes']['class']);
    $this->assertSame(['btn', 'btn-primary', 'my-3'], $form['actions']['checkout']['#attributes']['class']);

    // Without the register link, the alter still works and adds nothing.
    $form = [
      'actions' => [
        'checkout' => ['#type' => 'submit', '#attributes' => ['class' => []]],
      ],
    ];
    daisyui_ext_form_views_form_commerce_cart_form_default_alter($form, $form_state, 'views_form_commerce_cart_form_default_1');
    $this->assertArrayNotHasKey('register_more', $form['actions']);
    $this->assertSame(['btn', 'btn-primary', 'my-3'], $form['actions']['checkout']['#attributes']['class']);
  }

  /**
   * The sign-up link goes to node 156, with Camps ticked only for camps, and
   * the contact link to "Contact us", found by UUID.
   */
  public function testPreprocessCommerceProductSignupUrl(): void {
    // "Contact us" is found by UUID, whatever its id on this site.
    $contact = Node::create(['nid' => 5, 'type' => 'page', 'title' => 'Contact us', 'uuid' => DAISYUI_EXT_CONTACT_UUID]);
    $contact->save();

    // Summer camp activity: Camps is ticked.
    $variables = ['elements' => ['#commerce_product' => $this->mockProduct('activity', 107), '#view_mode' => 'full']];
    daisyui_ext_preprocess_commerce_product($variables);
    $this->assertContains('user.roles:authenticated', $variables['#cache']['contexts']);
    $url = $variables['signup_url'];
    $this->assertSame('entity.node.canonical', $url->getRouteName());
    $this->assertSame(['node' => 156], $url->getRouteParameters());
    $this->assertSame(['interests' => ['camps']], $url->getOption('query'));
    $this->assertEquals(['node' => 5], $variables['contact_url']->getRouteParameters());
    $this->assertNotContains('node_list', $variables['#cache']['tags']);
    // No variant_session view in this test: no sessions. The page clears
    // when sessions are added.
    $this->assertSame(0, $variables['session_count']);
    $this->assertContains('commerce_product_variation_list', $variables['#cache']['tags']);
    $this->assertFalse($variables['swim_test']);

    // The swim test product sells swim_test_slot sessions.
    $product = $this->mockProduct('activity', 116);
    $slot = $this->createMock(ProductVariationInterface::class);
    $slot->method('bundle')->willReturn('swim_test_slot');
    $product->method('getVariations')->willReturn([$slot]);
    $variables = ['elements' => ['#commerce_product' => $product, '#view_mode' => 'full']];
    daisyui_ext_preprocess_commerce_product($variables);
    $this->assertTrue($variables['swim_test']);

    // Another activity type: plain sign-up page.
    $variables = ['elements' => ['#commerce_product' => $this->mockProduct('activity', 108)]];
    daisyui_ext_preprocess_commerce_product($variables);
    $this->assertContains('user.roles:authenticated', $variables['#cache']['contexts']);
    $url = $variables['signup_url'];
    $this->assertSame('entity.node.canonical', $url->getRouteName());
    $this->assertSame(['node' => 156], $url->getRouteParameters());
    $this->assertSame([], $url->getOption('query'));
    // Not the full page (no view mode given): the view doesn't run.
    $this->assertArrayNotHasKey('session_count', $variables);

    // No "Contact us" on this site yet: no link, until a node is saved.
    $contact->delete();
    $variables = ['elements' => ['#commerce_product' => $this->mockProduct('activity', 108)]];
    daisyui_ext_preprocess_commerce_product($variables);
    $this->assertArrayNotHasKey('contact_url', $variables);
    $this->assertContains('node_list', $variables['#cache']['tags']);

    // Not an activity: no link variable, the cache context is still added.
    $variables = ['elements' => ['#commerce_product' => $this->mockProduct('default', 107)]];
    daisyui_ext_preprocess_commerce_product($variables);
    $this->assertArrayNotHasKey('signup_url', $variables);
    $this->assertContains('user.roles:authenticated', $variables['#cache']['contexts']);
  }

  /**
   * A full session card: "Full for now" when places are held in carts.
   */
  public function testSessionCardFullButton(): void {
    $template = $this->container->get('twig')
      ->load('themes/custom/daisyui_ext/templates/view/views-view-fields--variant-session--block-session.html.twig');
    $base = [
      'registration_status' => 'full',
      'fields' => [
        'product_id' => ['raw' => 1],
        'variation_id' => ['raw' => 2],
      ],
      'logged_in' => TRUE,
    ];

    $html = $template->render($base + ['spots_held' => TRUE]);
    $this->assertMatchesRegularExpression('/<button[^>]*disabled[^>]*>\s*Full for now\s*<\/button>/', $html);
    $this->assertStringContainsString("Some places are in carts that haven't been checked out yet. Check back tomorrow.", $html);
    $this->assertStringNotContainsString('Session full', $html);

    $html = $template->render($base + ['spots_held' => FALSE]);
    $this->assertMatchesRegularExpression('/<button[^>]*disabled[^>]*>\s*Session full\s*<\/button>/', $html);
    $this->assertStringNotContainsString('Full for now', $html);
    $this->assertStringNotContainsString('Check back tomorrow', $html);
  }

  /**
   * Before registration opens, a card gets the date, tags and max-age.
   */
  public function testSessionCardOpens(): void {
    require_once $this->root . '/modules/custom/picc_registration/picc_registration.module';
    $opens = new DrupalDateTime('+10 days', 'UTC');
    $product = $this->mockSessionProduct('Canoe Kids', $opens);
    $variation = $this->mockVariation('activity', 'Canoe Kids, June 28 to July 2, 2027', $product);

    $variables = ['view' => $this->mockView('variant_session'), 'row' => (object) ['_entity' => $variation]];
    daisyui_ext_preprocess_views_view_fields($variables);
    $this->assertSame(_picc_registration_format_opens($opens->getTimestamp()), $variables['registration_opens']);
    $this->assertSame('June 28 to July 2, 2027', $variables['session_label']);
    $this->assertContains('commerce_product:8', $variables['#cache']['tags']);
    $max_age = $variables['#cache']['max-age'];
    $this->assertGreaterThan(9 * 86400, $max_age);
    $this->assertLessThanOrEqual(10 * 86400, $max_age);

    // Registration already open: no date, the tags stay, no max-age limit.
    $product = $this->mockSessionProduct('Mini Canoe', NULL);
    $variation = $this->mockVariation('activity', 'Mini Canoe Monday & Wednesday, June 28 to August 25, 2027', $product);
    $variables = ['view' => $this->mockView('variant_session'), 'row' => (object) ['_entity' => $variation]];
    daisyui_ext_preprocess_views_view_fields($variables);
    $this->assertNull($variables['registration_opens']);
    $this->assertSame('Monday & Wednesday, June 28 to August 25, 2027', $variables['session_label']);
    $this->assertContains('commerce_product:8', $variables['#cache']['tags']);
    $this->assertSame(-1, $variables['#cache']['max-age']);
  }

  /**
   * Session labels drop the program name, other titles fall back.
   */
  public function testSessionLabel(): void {
    $product = $this->mockSessionProduct('Canoe Kids', NULL);
    $this->assertSame('July 5 to July 9, 2027', _daisyui_ext_session_label(
      $this->mockVariation('activity', 'Canoe Kids, July 5 to July 9, 2027', $product), $product));
    // A title that doesn't start with the program name: the card falls back
    // to the view's date field.
    $this->assertNull(_daisyui_ext_session_label(
      $this->mockVariation('activity', 'Summer week 1', $product), $product));
    // Only the program name: nothing left to show.
    $this->assertNull(_daisyui_ext_session_label(
      $this->mockVariation('activity', 'Canoe Kids', $product), $product));
    // Swim test slots keep their date field.
    $this->assertNull(_daisyui_ext_session_label(
      $this->mockVariation('swim_test_slot', 'Canoe Kids, July 5, 2027', $product), $product));
  }

  /**
   * On a French page, an English-only session is labelled in French.
   *
   * The program name and dates are French, the description stays English
   * until it's translated. A session with a French version keeps its title.
   */
  public function testSessionLabelFrench(): void {
    require_once $this->root . '/modules/custom/picc_registration/picc_registration.module';
    $this->enableModules(['language']);
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $french = $this->container->get('language_manager')->getLanguage('fr');
    $this->container->get('language.default')->set($french);
    $this->container->get('language_manager')->reset();
    $this->assertSame('fr', $this->container->get('language_manager')->getCurrentLanguage()->getId());
    // Translations are tested in picc_registration: hand back what was given.
    $repository = $this->createMock(EntityRepositoryInterface::class);
    $repository->method('getTranslationFromContext')->willReturnArgument(0);
    $this->container->set('entity.repository', $repository);

    $product_fr = $this->mockSessionProduct("Sprint d'été U12", NULL);
    $product = $this->mockSessionProduct('Summer sprint U12', NULL);
    $product->method('hasTranslation')->willReturnCallback(fn($langcode) => $langcode === 'fr');
    $product->method('getTranslation')->with('fr')->willReturn($product_fr);

    // English only: built in French from the program and dates.
    $variation = $this->mockDatedVariation('Summer sprint U12 Mornings, June 28 to August 20, 2027', 'en', $product, 'Mornings');
    $expected = 'Mornings, ' . _picc_registration_date_range('2027-06-28', '2027-08-20', 'fr');
    $this->assertSame($expected, _daisyui_ext_session_label($variation, $product));
    $this->assertStringStartsWith('Mornings, du 28 ', $expected);

    // Translated: the stored French title, with the French program name.
    $variation = $this->mockDatedVariation("Sprint d'été U12, du 28 juin au 20 août 2027", 'fr', $product, '');
    $this->assertSame('du 28 juin au 20 août 2027', _daisyui_ext_session_label($variation, $product));
  }

  /**
   * Cards before opening show the date and no register link, even logged in.
   */
  public function testSessionCardOpensTemplate(): void {
    $template = $this->container->get('twig')
      ->load('themes/custom/daisyui_ext/templates/view/views-view-fields--variant-session--block-session.html.twig');
    $base = [
      'registration_status' => 'available',
      'fields' => [
        'product_id' => ['raw' => 1],
        'variation_id' => ['raw' => 2],
        'field_date_range' => ['content' => 'June 28 - July 02 2027'],
      ],
      'logged_in' => TRUE,
      'session_label' => 'June 28 to July 2, 2027',
    ];
    $html = $template->render($base + ['registration_opens' => 'January 11, 2027']);
    $this->assertStringContainsString('Opens January 11, 2027', $html);
    $this->assertStringContainsString('June 28 to July 2, 2027', $html);
    $this->assertStringNotContainsString('June 28 - July 02 2027', $html);
    $this->assertStringNotContainsString('Register for this session', $html);
    $this->assertStringNotContainsString('<a', $html);

    // Without a label, the card uses the view's date field.
    $html = $template->render(['session_label' => NULL, 'registration_opens' => 'January 11, 2027'] + $base);
    $this->assertStringContainsString('June 28 - July 02 2027', $html);
  }

  /**
   * The program page aside: opening date box, or "No sessions are open right now".
   */
  public function testProductAside(): void {
    $template = $this->container->get('twig')
      ->load('themes/custom/daisyui_ext/templates/commerce/commerce-product--activity--full.html.twig');
    $base = [
      'attributes' => new Attribute(),
      'product' => [],
      'logged_in' => FALSE,
      'signup_url' => Url::fromUri('base:stay-loop', ['query' => ['interests' => ['camps']]]),
      'contact_url' => Url::fromUri('base:contact-us'),
    ];

    $html = $template->render($base + ['registration_opens' => 'January 11, 2027']);
    $this->assertStringContainsString('Registration opens January 11, 2027', $html);
    $this->assertMatchesRegularExpression('#<a class="btn btn-primary[^"]*" href="[^"]*stay-loop\?interests[^"]*">Get an email when registration opens</a>#', $html);
    $this->assertStringNotContainsString('Get club news by email', $html);
    $this->assertStringNotContainsString('Log in to register', $html);

    // Swim test with no times yet: times come after camp registration opens.
    $html = $template->render($base + ['registration_opens' => 'January 11, 2027', 'swim_test' => TRUE]);
    $this->assertStringContainsString("We'll post swim test times after camp registration opens.", $html);
    $this->assertStringContainsString("stay-loop?interests%5B0%5D=camps\">Get an email when they're posted.</a>", $html);
    $this->assertStringNotContainsString('You can pick a session', $html);
    // Once times are posted, it lists them like any program.
    $html = $template->render($base + ['registration_opens' => 'January 11, 2027', 'swim_test' => TRUE, 'session_count' => 3]);
    $this->assertStringContainsString('You can pick a session', $html);
    $this->assertStringNotContainsString('swim test times after', $html);

    $html = $template->render($base + ['registration_opens' => NULL]);
    $this->assertStringContainsString("No sessions are open right now", $html);
    $this->assertMatchesRegularExpression('#<a href="[^"]*stay-loop\?interests[^"]*">Get an email when new sessions are posted\.</a>#', $html);
    $this->assertStringContainsString('<a href="/contact-us">contact us</a>', $html);
    $this->assertStringNotContainsString('Full or finished', $html);

    // No "Contact us" page: the sentence, with no link.
    $html = $template->render(['contact_url' => NULL] + $base + ['registration_opens' => NULL]);
    $this->assertStringContainsString('<p>Please contact us for more information.</p>', $html);
    $this->assertStringNotContainsString('href=""', $html);
  }

  /**
   * The birth date input takes the field's label.
   */
  public function testParticipantBirthDateName(): void {
    $form = [
      '#form_id' => 'profile_participant_add_form',
      'field_birth_date' => ['widget' => [0 => ['value' => ['#type' => 'datetime', '#title' => 'Birth date']]]],
    ];
    daisyui_ext_form_alter($form, new FormState(), 'profile_participant_add_form');
    $process = $form['field_birth_date']['widget'][0]['value']['#process'];
    // Core's datetime processing still runs, then the theme's callback.
    $this->assertContains(['Drupal\Core\Datetime\Element\Datetime', 'processDatetime'], $process);
    $this->assertSame('_daisyui_ext_datetime_date_title', end($process));

    $element = _daisyui_ext_datetime_date_title([
      '#title' => 'Birth date',
      'date' => ['#title' => 'Date', '#title_display' => 'invisible'],
    ]);
    $this->assertSame('Birth date', $element['date']['#title']);
    $this->assertSame('invisible', $element['date']['#title_display']);

    // Other forms are left alone.
    $form = [
      '#form_id' => 'user_form',
      'field_birth_date' => ['widget' => [0 => ['value' => ['#type' => 'datetime']]]],
    ];
    daisyui_ext_form_alter($form, new FormState(), 'user_form');
    $this->assertArrayNotHasKey('#process', $form['field_birth_date']['widget'][0]['value']);
  }

  /**
   * Each pickup legend names its contact.
   */
  public function testParticipantPickupLegends(): void {
    $form = ['#form_id' => 'profile_participant_edit_form'];
    foreach ([1, 2, 3] as $n) {
      $form["field_emercency_contact_{$n}_pickup"] = ['widget' => ['#type' => 'radios', '#title' => 'Authorized for pickup']];
    }
    daisyui_ext_form_alter($form, new FormState(), 'profile_participant_edit_form');
    $this->assertSame('Primary contact: authorized for pickup', (string) $form['field_emercency_contact_1_pickup']['widget']['#title']);
    $this->assertSame('Secondary contact: authorized for pickup', (string) $form['field_emercency_contact_2_pickup']['widget']['#title']);
    $this->assertSame('Third contact: authorized for pickup', (string) $form['field_emercency_contact_3_pickup']['widget']['#title']);
  }

  /**
   * Vertical tabs print no label, other elements keep theirs.
   */
  public function testVerticalTabsLabel(): void {
    $variables = ['element' => ['#type' => 'vertical_tabs'], 'label_display' => 'invisible'];
    daisyui_ext_preprocess_form_element($variables);
    $this->assertSame('none', $variables['label_display']);

    $variables = ['element' => ['#type' => 'textfield'], 'label_display' => 'before'];
    daisyui_ext_preprocess_form_element($variables);
    $this->assertSame('before', $variables['label_display']);
  }

  /**
   * A single field is wrapped in a div, not a fieldset with no legend.
   */
  public function testFormElementWrapper(): void {
    $template = $this->container->get('twig')->load('themes/custom/daisyui_ext/templates/forms/form-element.html.twig');
    $html = $template->render([
      'element' => ['#daisy_ui_form' => ['wrapper_tag' => 'fieldset', 'wrapper_class' => 'fieldset'], '#type' => 'email'],
      'attributes' => new Attribute(),
      'name' => 'mail',
      'label_display' => 'before',
      'label' => '<label for="edit-mail">Email address</label>',
      'children' => '<input type="email" id="edit-mail">',
      'description_display' => 'after',
      'description' => ['content' => 'We send your password link here.', 'attributes' => new Attribute()],
    ]);
    $this->assertStringStartsWith('<div class="fieldset mb-4', trim($html));
    $this->assertStringNotContainsString('<fieldset', $html);
    $this->assertStringEndsWith('</div>', trim($html));
    // Descriptions still show where the base theme asks for a fieldset.
    $this->assertStringContainsString('We send your password link here.', $html);
  }

  /**
   * Family discounts: shared ones once, differing sessions say so.
   */
  public function testSessionDiscounts(): void {
    $common = [0, 10, 15, 20, 0];
    $on_sale = $this->mockDiscountVariation('activity', $common);
    $sale_manager = new class($on_sale) {

      public function __construct(protected object $onSale) {}

      public function getVariationSaleDisplay(object $variation): ?array {
        return $variation === $this->onSale ? ['percent' => 20] : NULL;
      }

    };
    $this->container->set('picc_discount.sale_manager', $sale_manager);
    $view = $this->mockResultView([
      0 => $this->mockDiscountVariation('activity', $common),
      1 => $this->mockDiscountVariation('activity', [0, 7, 12, 20, 0]),
      2 => $this->mockDiscountVariation('activity', $common),
      3 => $this->mockDiscountVariation('activity', [0, 0, 0, 0, 0]),
      // A sale doesn't count, and says the sale replaces the discount. A swim
      // test slot gets no note.
      4 => $on_sale,
      5 => $on_sale,
      6 => $this->mockDiscountVariation('swim_test_slot', [0, 0, 0, 0, 0]),
    ]);

    $variables = ['view' => $view];
    daisyui_ext_preprocess_views_view_unformatted($variables);
    $this->assertSame(['10% for second person', '15% for third person', '20% for fourth person'], array_map('strval', $variables['family_discounts']));

    $notes = [];
    foreach (range(0, 6) as $index) {
      $variables = ['view' => $view, 'row' => (object) ['index' => $index]];
      _daisyui_ext_session_card_discounts($variables);
      $notes[$index] = isset($variables['session_discounts']) ? implode(', ', array_map('strval', $variables['session_discounts'])) : ($variables['no_family_discount'] ?? (isset($variables['sale_replaces_discount']) ? 'sale' : NULL));
    }
    $this->assertSame([
      0 => NULL,
      1 => '7% for second person, 12% for third person, 20% for fourth person',
      2 => NULL,
      3 => TRUE,
      4 => 'sale',
      5 => 'sale',
      6 => NULL,
    ], $notes);

    // No session with a family discount: no block, no notes.
    drupal_static_reset('_daisyui_ext_session_discounts');
    $view = $this->mockResultView([0 => $this->mockDiscountVariation('activity', [0, 0, 0, 0, 0])]);
    $variables = ['view' => $view];
    daisyui_ext_preprocess_views_view_unformatted($variables);
    $this->assertSame([], $variables['family_discounts']);
    $variables = ['view' => $view, 'row' => (object) ['index' => 0]];
    _daisyui_ext_session_card_discounts($variables);
    $this->assertArrayNotHasKey('no_family_discount', $variables);

    // The templates print the block once and the card notes.
    $twig = $this->container->get('twig');
    $html = $twig->load('themes/custom/daisyui_ext/templates/view/views-view-unformatted--variant-session--block-session.html.twig')
      ->render(['family_discounts' => ['10% for second person'], 'rows' => [['content' => 'CARD', 'attributes' => new Attribute()]]]);
    $this->assertSame(1, substr_count($html, 'Family discounts'));
    $this->assertStringContainsString('10% for second person', $html);
    $this->assertLessThan(strpos($html, 'CARD'), strpos($html, 'Family discounts'));
    $card = $twig->load('themes/custom/daisyui_ext/templates/view/views-view-fields--variant-session--block-session.html.twig');
    $base = ['fields' => [], 'session_label' => 'June 28 to July 2, 2027'];
    $this->assertStringContainsString('No family discount for this session.', $card->render($base + ['no_family_discount' => TRUE]));
    $html = $card->render($base + ['session_discounts' => ['7% for second person', '12% for third person']]);
    $this->assertStringContainsString('Family discount for this session: 7% for second person, 12% for third person', $html);
    $this->assertStringNotContainsString('Family discounts', $card->render($base));
    $this->assertStringContainsString('The sale price replaces the family discount.', $card->render($base + ['sale_replaces_discount' => TRUE]));
  }

  /**
   * Program groups are named from the term in the page's language.
   */
  public function testProgramGroupTitle(): void {
    $english = $this->createMock(ContentEntityInterface::class);
    $french = $this->createMock(ContentEntityInterface::class);
    $french->method('label')->willReturn('Programme de sprint');
    $french->method('getCacheTags')->willReturn(['taxonomy_term:108']);
    $french->method('getCacheContexts')->willReturn([]);
    $french->method('getCacheMaxAge')->willReturn(-1);
    $repository = $this->createMock(EntityRepositoryInterface::class);
    $repository->method('getTranslationFromContext')->with($english)->willReturn($french);
    $this->container->set('entity.repository', $repository);

    // The group's first program isn't translated, so Views named the group
    // in English.
    $items = $this->createMock(FieldItemListInterface::class);
    $items->method('__get')->with('entity')->willReturn($english);
    $product = $this->createMock(ProductInterface::class);
    $product->method('hasField')->with('field_acivity_type')->willReturn(TRUE);
    $product->method('get')->with('field_acivity_type')->willReturn($items);
    $view = new class($product) {

      public array $result;

      public function __construct(ProductInterface $product) {
        $this->result = [4 => (object) ['_entity' => $product]];
      }

      public function id(): string {
        return 'programs';
      }

    };
    $variables = ['view' => $view, 'title' => 'Sprint program', 'rows' => [4 => []]];
    daisyui_ext_preprocess_views_view_unformatted($variables);
    $this->assertSame('Programme de sprint', $variables['title']);
    $this->assertContains('taxonomy_term:108', $variables['#cache']['tags']);

    // Ungrouped blocks have no title and stay as they are.
    $variables = ['view' => $view, 'title' => '', 'rows' => [4 => []]];
    daisyui_ext_preprocess_views_view_unformatted($variables);
    $this->assertSame('', $variables['title']);
    $this->assertArrayNotHasKey('#cache', $variables);
  }

  /**
   * Builds a session mock with family discounts for persons 1 to 5+.
   */
  protected function mockDiscountVariation(string $bundle, array $percents): ProductVariationInterface {
    $names = ['field_discount_1', 'field_discount_2', 'field_discount_3', 'field_discount_4', 'field_discount_5_up'];
    $variation = $this->createMock(ProductVariationInterface::class);
    $variation->method('bundle')->willReturn($bundle);
    $variation->method('hasField')->willReturnCallback(fn($name) => in_array($name, $names, TRUE));
    $variation->method('get')->willReturnCallback(function ($name) use ($names, $percents) {
      $items = $this->createMock(FieldItemListInterface::class);
      $items->method('__get')->with('value')->willReturn($percents[array_search($name, $names, TRUE)]);
      return $items;
    });
    return $variation;
  }

  /**
   * Builds a variant_session view mock with result rows.
   */
  protected function mockResultView(array $entities): object {
    return new class($entities) {

      public array $result = [];

      public function __construct(array $entities) {
        foreach ($entities as $index => $entity) {
          $this->result[$index] = (object) ['_entity' => $entity, 'index' => $index];
        }
      }

      public function id(): string {
        return 'variant_session';
      }

    };
  }

  /**
   * Builds a product mock with a label and an optional opening date.
   */
  protected function mockSessionProduct(string $label, ?DrupalDateTime $opens): ProductInterface {
    $items = $this->createMock(FieldItemListInterface::class);
    $items->method('isEmpty')->willReturn($opens === NULL);
    $items->method('__get')->with('date')->willReturn($opens);
    $product = $this->createMock(ProductInterface::class);
    $product->method('label')->willReturn($label);
    $product->method('hasField')->willReturn(TRUE);
    $product->method('get')->with('field_registration_opens')->willReturn($items);
    $product->method('getCacheTags')->willReturn(['commerce_product:8']);
    $product->method('getCacheContexts')->willReturn([]);
    $product->method('getCacheMaxAge')->willReturn(-1);
    $product->method('getTranslationLanguages')->willReturn([]);
    return $product;
  }

  /**
   * Builds a session (variation) mock.
   */
  protected function mockVariation(string $bundle, string $title, ProductInterface $product, string $langcode = 'en'): ProductVariationInterface {
    $variation = $this->createMock(ProductVariationInterface::class);
    $variation->method('language')->willReturn(new Language(['id' => $langcode]));
    $variation->method('getEntityTypeId')->willReturn('commerce_product_variation');
    $variation->method('bundle')->willReturn($bundle);
    $variation->method('label')->willReturn($title);
    $variation->method('getProduct')->willReturn($product);
    $variation->method('getTranslationLanguages')->willReturn([]);
    return $variation;
  }

  /**
   * Builds a session mock with a language, dates and a description.
   */
  protected function mockDatedVariation(string $title, string $langcode, ProductInterface $product, string $desc): ProductVariationInterface {
    $variation = $this->mockVariation('activity', $title, $product, $langcode);
    $variation->method('hasField')->willReturn(TRUE);
    $variation->method('get')->willReturnCallback(function ($name) use ($desc) {
      $items = $this->createMock(FieldItemListInterface::class);
      $items->method('isEmpty')->willReturn(FALSE);
      $values = $name === 'field_date_range'
        ? ['value' => '2027-06-28', 'end_value' => '2027-08-20']
        : ['value' => $desc];
      $items->method('__get')->willReturnCallback(fn($key) => $values[$key] ?? NULL);
      return $items;
    });
    return $variation;
  }

  /**
   * Builds a view mock with an id.
   */
  protected function mockView(string $id): object {
    return new class($id) {

      public function __construct(protected string $id) {}

      public function id(): string {
        return $this->id;
      }

    };
  }

  /**
   * Builds a product mock with a bundle and an activity type term id.
   */
  protected function mockProduct(string $bundle, int $tid): ProductInterface {
    $items = $this->createMock(FieldItemListInterface::class);
    $items->method('__get')->with('target_id')->willReturn($tid);
    $product = $this->createMock(ProductInterface::class);
    $product->method('bundle')->willReturn($bundle);
    $product->method('hasField')->with('field_acivity_type')->willReturn(TRUE);
    $product->method('get')->with('field_acivity_type')->willReturn($items);
    return $product;
  }

}
