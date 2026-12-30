<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\picc_ext\Plugin\Ck5BlockEmbed\ProgramCards;
use Drupal\picc_ext\Plugin\CKEditor5Plugin\BlockEmbedButton;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the editor's Embed Block picker: program cards only.
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class BlockEmbedPickerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'filter', 'editor', 'ckeditor5', 'views', 'block', 'block_content', 'ck5_block_embed', 'commerce_product', 'picc_discount', 'picc_ext'];

  /**
   * Only view blocks, through ProgramCards, with the programs card blocks.
   */
  public function testPicker(): void {
    $manager = $this->container->get('plugin.manager.ck5_block_embed');
    $this->assertSame(['view_block'], array_keys($manager->getDefinitions()));
    $this->assertSame('Program cards', (string) $manager->getDefinition('view_block')['label']);

    $saved = json_encode(['view_id' => 'programs', 'display_id' => 'block_sprint']);
    $plugin = $manager->createInstance('view_block', ['block_id' => $saved]);
    $this->assertInstanceOf(ProgramCards::class, $plugin);
    $form = $plugin->buildConfigurationForm([], new FormState());
    $expected = [];
    foreach (['block_camps', 'block_sprint', 'block_adults', 'block_sale', 'block_card'] as $display_id) {
      $expected[] = json_encode(['view_id' => 'programs', 'display_id' => $display_id]);
    }
    // The same option values view_block stores, so the tag doesn't change.
    $this->assertSame($expected, array_keys($form['block_id']['#options']));
    $this->assertSame('Summer camps', (string) $form['block_id']['#options'][$expected[0]]);
    $this->assertSame($saved, $form['block_id']['#default_value']);
    $this->assertSame('Program cards', (string) $form['block_id']['#title']);

    // A new embed starts on the first choice. One saved for another view
    // doesn't keep a value the list can't show.
    $form = $manager->createInstance('view_block', [])->buildConfigurationForm([], new FormState());
    $this->assertSame($expected[0], $form['block_id']['#default_value']);
    $other = json_encode(['view_id' => 'content', 'display_id' => 'block_1']);
    $form = $manager->createInstance('view_block', ['block_id' => $other])->buildConfigurationForm([], new FormState());
    $this->assertSame($expected[0], $form['block_id']['#default_value']);
    $this->assertSame('Programs with a sale price', (string) $form['block_id']['#options'][$expected[3]]);
    $this->assertSame('All programs, grouped by type', (string) $form['block_id']['#options'][$expected[4]]);
    $this->assertStringContainsString('To change them later', (string) $form['block_id']['#description']);
  }

  /**
   * Plain words on the toolbar button, the dialog title and its button.
   */
  public function testWording(): void {
    $definition = $this->container->get('plugin.manager.ckeditor5.plugin')->getDefinition('ck5_block_embed_ck5BlockEmbed:default');
    $this->assertSame(BlockEmbedButton::class, $definition->getClass());
    $this->assertSame('Insert cards or block', (string) $definition->getToolbarItems()['ck5BlockEmbed__default']['label']);
    $this->assertSame('Insert cards or block', BlockEmbedButton::label());

    $route = $this->container->get('router.route_provider')->getRouteByName('ck5_block_embed.dialog');
    $this->assertSame('Insert cards or block', $route->getDefault('_title'));
    $this->assertNull($route->getDefault('_title_callback'));

    $form = ['actions' => ['submit' => ['#value' => 'Embed block']]];
    picc_ext_form_ck5_block_embed_dialog_form_alter($form);
    $this->assertSame('Insert', (string) $form['actions']['submit']['#value']);
  }

}
