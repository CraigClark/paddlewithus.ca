<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\block\Entity\Block;
use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\picc_ext\HomeBannerMigrator;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the move of the home hero block into a Banner block.
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class HomeBannerMigratorTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node', 'field', 'text', 'filter', 'file', 'image', 'media', 'link', 'language', 'path_alias', 'block', 'block_content', 'picc_ext'];

  /**
   * {@inheritdoc}
   *
   * The test's own body field skips the text module's per-type defaults.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * The hero photo.
   */
  protected Media $photo;

  /**
   * The 2 pages the buttons link to.
   *
   * @var \Drupal\node\NodeInterface[]
   */
  protected array $pages = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('block_content');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['image', 'media', 'language']);
    $this->container->get('theme_installer')->install(['stark']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->createMediaType('image', ['id' => 'image']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    BlockContentType::create(['id' => 'banner', 'label' => 'Banner'])->save();
    FieldStorageConfig::create(['field_name' => 'body', 'entity_type' => 'block_content', 'type' => 'text_with_summary'])->save();
    FieldConfig::create(['field_name' => 'body', 'entity_type' => 'block_content', 'bundle' => 'basic'])->save();
    $fields = [
      'field_banner_eyebrow' => ['string', []],
      'field_banner_title' => ['string', []],
      'field_banner_text' => ['string_long', []],
      'field_banner_image' => ['entity_reference', ['target_type' => 'media']],
      'field_banner_primary' => ['link', []],
      'field_banner_secondary' => ['link', []],
    ];
    foreach ($fields as $name => [$type, $storage]) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'block_content', 'type' => $type, 'settings' => $storage])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'block_content', 'bundle' => 'banner', 'translatable' => $name !== 'field_banner_image'])->save();
    }
    $this->photo = Media::create(['bundle' => 'image', 'name' => 'Canoe kids']);
    $this->photo->save();
    // Pad the node IDs, so a link by node ID would point at the wrong page.
    foreach (['Filler', 'Summer camps', 'Join the sprint team'] as $title) {
      $this->pages[] = $node = Node::create(['type' => 'page', 'title' => $title]);
      $node->save();
    }
  }

  /**
   * Block 11's body as it is on the site, with this test's UUIDs.
   *
   * The buttons' hrefs are local node IDs (/node/159, /node/167) that don't
   * match the test's pages, like on prod. Only the UUIDs do.
   */
  protected function heroBody(string $extra = ''): string {
    return '<section class="picc-hero">
  <drupal-media data-entity-type="media" data-entity-uuid="' . $this->photo->uuid() . '" data-view-mode="hero"></drupal-media>
  <div class="picc-hero__body">
    <p class="picc-eyebrow">Petrie Island Canoe Club, Ottawa</p>
    <h1>Paddling summer camps and sprint canoe-kayak in Orléans</h1>
    <p class="picc-lead">Kids start in camp. Some go on to race. Adults train with us too. Whatever brings you to the water, there\'s a spot for you.</p>' . $extra . '
    <p class="picc-actions">
      <a class="btn" href="/node/159" data-entity-type="node" data-entity-uuid="' . $this->pages[1]->uuid() . '" data-entity-substitution="canonical">Find a summer camp</a><br>
      <a class="btn btn-outline" href="/node/167" data-entity-type="node" data-entity-uuid="' . $this->pages[2]->uuid() . '" data-entity-substitution="canonical">Join the sprint team</a>
    </p>
  </div>
</section>';
  }

  /**
   * Creates the home hero block and its placement.
   */
  protected function homeHero(string $body): BlockContent {
    $block = BlockContent::create([
      'type' => 'basic',
      'info' => 'Home hero',
      'body' => ['value' => $body, 'format' => 'full_html'],
    ]);
    $block->save();
    Block::create([
      'id' => HomeBannerMigrator::PLACEMENT,
      'theme' => 'stark',
      'region' => 'content',
      'plugin' => 'block_content:' . $block->uuid(),
      'settings' => ['id' => 'block_content:' . $block->uuid(), 'label' => 'Home hero', 'label_display' => '0'],
      'visibility' => ['request_path' => ['id' => 'request_path', 'negate' => FALSE, 'pages' => '<front>']],
    ])->save();
    return $block;
  }

  /**
   * The dry run reports. --apply creates the Banner block and repoints.
   */
  public function testMove(): void {
    $source = $this->homeHero($this->heroBody());
    $migrator = $this->container->get('picc_ext.home_banner_migrator');

    $report = implode("\n", $migrator->run());
    $id = $source->id();
    $this->assertStringContainsString("Block $id en: photo: " . $this->photo->id(), $report);
    $this->assertStringContainsString("Block $id en: line above the title: Petrie Island Canoe Club, Ottawa", $report);
    $this->assertStringContainsString("Block $id en: title: Paddling summer camps and sprint canoe-kayak in Orléans", $report);
    $this->assertStringContainsString('primary button: Find a summer camp -> entity:node/' . $this->pages[1]->id(), $report);
    $this->assertStringContainsString('secondary button: Join the sprint team -> entity:node/' . $this->pages[2]->id(), $report);
    $this->assertStringContainsString("Block $id fr: no translation. Add it on the new Banner block after the move.", $report);
    $this->assertStringContainsString('Dry run: nothing saved.', $report);
    $this->assertNull($this->container->get('entity.repository')->loadEntityByUuid('block_content', HomeBannerMigrator::UUID));
    $this->assertSame('block_content:' . $source->uuid(), Block::load(HomeBannerMigrator::PLACEMENT)->getPluginId());

    $report = implode("\n", $migrator->run(TRUE));
    $banner = $this->container->get('entity.repository')->loadEntityByUuid('block_content', HomeBannerMigrator::UUID);
    $this->assertStringContainsString('Created Banner block ' . $banner->id(), $report);
    $this->assertSame('banner', $banner->bundle());
    $this->assertSame('Home hero', $banner->label());
    $this->assertSame('en', $banner->language()->getId());
    $this->assertSame((int) $this->photo->id(), (int) $banner->get('field_banner_image')->target_id);
    $this->assertSame('Petrie Island Canoe Club, Ottawa', $banner->get('field_banner_eyebrow')->value);
    $this->assertSame('Paddling summer camps and sprint canoe-kayak in Orléans', $banner->get('field_banner_title')->value);
    $this->assertStringStartsWith('Kids start in camp.', $banner->get('field_banner_text')->value);
    $this->assertSame('entity:node/' . $this->pages[1]->id(), $banner->get('field_banner_primary')->uri);
    $this->assertSame('Find a summer camp', $banner->get('field_banner_primary')->title);
    $this->assertSame('entity:node/' . $this->pages[2]->id(), $banner->get('field_banner_secondary')->uri);
    $this->assertSame('Join the sprint team', $banner->get('field_banner_secondary')->title);

    // The placement now shows the new block, with its dependency.
    $placement = Block::load(HomeBannerMigrator::PLACEMENT);
    $this->assertSame('block_content:' . HomeBannerMigrator::UUID, $placement->getPluginId());
    $this->assertSame('block_content:' . HomeBannerMigrator::UUID, $placement->get('settings')['id']);
    $this->assertSame('Home hero', $placement->label());
    $this->assertSame(['block_content:banner:' . HomeBannerMigrator::UUID], $placement->getDependencies()['content']);
    $this->assertSame('<front>', $placement->getVisibility()['request_path']['pages']);

    // Without the Trash module the old block is deleted outright here. On
    // the site, Trash makes it a soft delete.
    $this->assertNull(BlockContent::load($id));

    $this->assertSame(['Already moved: the placement shows Banner block ' . $banner->id() . '.'], $migrator->run(TRUE));
  }

  /**
   * A translation of the hero moves to the Banner block's translation.
   */
  public function testTranslation(): void {
    $source = $this->homeHero($this->heroBody());
    $source->addTranslation('fr', ['info' => 'Héros', 'body' => ['value' => str_replace('Paddling summer camps and sprint canoe-kayak in Orléans', 'Camps de pagaie à Orléans', $this->heroBody()), 'format' => 'full_html']])->save();
    $report = implode("\n", $this->container->get('picc_ext.home_banner_migrator')->run(TRUE));
    $this->assertStringNotContainsString('no translation', $report);
    $banner = $this->container->get('entity.repository')->loadEntityByUuid('block_content', HomeBannerMigrator::UUID);
    $this->assertTrue($banner->hasTranslation('fr'));
    $this->assertSame('Camps de pagaie à Orléans', $banner->getTranslation('fr')->get('field_banner_title')->value);
    $this->assertSame('Paddling summer camps and sprint canoe-kayak in Orléans', $banner->get('field_banner_title')->value);
  }

  /**
   * Content no field takes stops the move, and nothing changes.
   */
  public function testUnexpectedContent(): void {
    $source = $this->homeHero($this->heroBody('<p>Registration opens January 11.</p><br>'));
    $report = implode("\n", $this->container->get('picc_ext.home_banner_migrator')->run(TRUE));
    $this->assertStringContainsString('not moved: unexpected content: <p>, <br>', $report);
    $this->assertStringContainsString('Nothing moved. Fix the hero by hand first.', $report);
    $this->assertNull($this->container->get('entity.repository')->loadEntityByUuid('block_content', HomeBannerMigrator::UUID));
    $this->assertSame('block_content:' . $source->uuid(), Block::load(HomeBannerMigrator::PLACEMENT)->getPluginId());
    $this->assertNotNull(BlockContent::load($source->id()));

    // Content after the hero section would be lost too.
    $source->set('body', ['value' => $this->heroBody() . '<p>More.</p>', 'format' => 'full_html'])->save();
    $report = implode("\n", $this->container->get('picc_ext.home_banner_migrator')->run(TRUE));
    $this->assertStringContainsString('content outside the hero section', $report);
    $this->assertNull($this->container->get('entity.repository')->loadEntityByUuid('block_content', HomeBannerMigrator::UUID));
  }

}
