<?php

namespace Drupal\Tests\daisyui_ext\Kernel;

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

}
