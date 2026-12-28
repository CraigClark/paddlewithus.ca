<?php

namespace Drupal\Tests\daisyui_ext\Kernel;

use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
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
 */
#[Group('daisyui_ext')]
#[RunTestsInSeparateProcesses]
class DaisyuiExtPreprocessTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once $this->root . '/themes/custom/daisyui_ext/daisyui_ext.theme';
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
   * The sign-up link goes to node 156, with Camps ticked only for camps.
   */
  public function testPreprocessCommerceProductSignupUrl(): void {
    // Summer camp activity: Camps is ticked.
    $variables = ['elements' => ['#commerce_product' => $this->mockProduct('activity', 107)]];
    daisyui_ext_preprocess_commerce_product($variables);
    $this->assertContains('user.roles:authenticated', $variables['#cache']['contexts']);
    $url = $variables['signup_url'];
    $this->assertSame('entity.node.canonical', $url->getRouteName());
    $this->assertSame(['node' => 156], $url->getRouteParameters());
    $this->assertSame(['interests' => ['camps']], $url->getOption('query'));

    // Another activity type: plain sign-up page.
    $variables = ['elements' => ['#commerce_product' => $this->mockProduct('activity', 108)]];
    daisyui_ext_preprocess_commerce_product($variables);
    $this->assertContains('user.roles:authenticated', $variables['#cache']['contexts']);
    $url = $variables['signup_url'];
    $this->assertSame('entity.node.canonical', $url->getRouteName());
    $this->assertSame(['node' => 156], $url->getRouteParameters());
    $this->assertSame([], $url->getOption('query'));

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
