<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the content import refuses an entity in the Trash (H16).
 *
 * Its own class: with Trash on, every delete in ContentDeployTest would
 * be a soft delete.
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class ContentDeployTrashTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node', 'field', 'text', 'filter', 'trash', 'picc_ext'];

  /**
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'trash']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'body', 'entity_type' => 'node', 'type' => 'text_with_summary'])->save();
    FieldConfig::create(['field_name' => 'body', 'entity_type' => 'node', 'bundle' => 'page'])->save();
    $this->config('trash.settings')->set('enabled_entity_types', ['node' => []])->save();
    $this->container->get('kernel')->rebuildContainer();
    // The importer must get the rebuilt Trash manager.
    $this->container = \Drupal::getContainer();
    User::create(['name' => 'owner'])->save();
  }

  /**
   * A page in the target's Trash isn't created again: it's refused.
   */
  public function testTrashed(): void {
    $page = Node::create(['type' => 'page', 'title' => 'Camps', 'body' => ['value' => '<p>Old</p>', 'format' => 'plain_text']]);
    $page->save();
    $export = $this->container->get('picc_ext.content_exporter')->build("fields:\n  node.page: [body]\nentities:\n  node:\n    - uuid: " . $page->uuid() . "\n");
    $export['entities'][0]['translations']['en']['fields']['body'][0]['value'] = '<p>New</p>';
    $page->delete();
    $this->assertNull(Node::load($page->id()), 'The page is in the Trash.');

    $this->container->get('state')->set('system.maintenance_mode', TRUE);
    $lines = $this->container->get('picc_ext.content_importer')->run($export, TRUE, 'owner');
    $this->assertContains('REFUSED: node ' . $page->uuid() . " (Camps) is in this site's Trash. Restore or purge it by hand first.", $lines);
    $this->assertSame('Nothing saved.', end($lines));
    $count = $this->container->get('database')->select('node')->countQuery()->execute()->fetchField();
    $this->assertSame('1', (string) $count);
  }

}
