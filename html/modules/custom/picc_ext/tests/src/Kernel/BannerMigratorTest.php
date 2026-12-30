<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\picc_ext\BannerMigrator;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the move of body heroes into the banner page title fields.
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class BannerMigratorTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node', 'field', 'text', 'filter', 'file', 'image', 'media', 'link', 'language', 'path_alias', 'picc_ext'];

  /**
   * {@inheritdoc}
   *
   * The test's own body field skips the text module's per-type defaults.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['image', 'media', 'language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->createMediaType('image', ['id' => 'image']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $fields = [
      'body' => ['text_with_summary', []],
      'field_banner' => ['boolean', []],
      'field_page_primary_image' => ['entity_reference', ['target_type' => 'media']],
      'field_banner_text' => ['string_long', []],
      'field_banner_primary' => ['link', []],
      'field_banner_secondary' => ['link', []],
    ];
    foreach ($fields as $name => [$type, $storage]) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => $type, 'settings' => $storage])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'page', 'translatable' => !in_array($name, ['field_banner', 'field_page_primary_image'], TRUE)])->save();
    }
  }

  /**
   * A page with a hand-built hero, and a French copy without one.
   */
  protected function heroPage(Media $hero_photo, ?Media $primary = NULL): Node {
    $body = '<section class="picc-hero">
  <drupal-media data-entity-type="media" data-entity-uuid="' . $hero_photo->uuid() . '" data-view-mode="hero"></drupal-media>
  <div class="picc-hero__body">
    <h1>Summer camps</h1>
    <p class="picc-lead">Kids paddle on
      Petrie Island.</p>
    <p class="picc-actions"><a class="btn" href="#camps">Choose a camp</a><a class="btn btn-outline" href="/node/5">Contact us</a></p>
  </div>
</section>

<section class="picc-section" id="camps"><h2>Camps</h2></section>';
    $node = Node::create([
      'type' => 'page',
      'title' => 'Summer camps',
      'body' => ['value' => $body, 'summary' => 'Search text.', 'format' => 'full_html'],
      'field_page_primary_image' => $primary,
    ]);
    $node->save();
    $node->addTranslation('fr', ['title' => 'Camps d’été', 'body' => ['value' => '<p>Bonjour</p>', 'format' => 'full_html']])->save();
    return $node;
  }

  /**
   * The dry run reports and saves nothing. --apply moves the hero.
   */
  public function testMove(): void {
    $photo = Media::create(['bundle' => 'image', 'name' => 'Hero']);
    $photo->save();
    $node = $this->heroPage($photo);
    $migrator = $this->container->get('picc_ext.banner_migrator');
    $this->assertInstanceOf(BannerMigrator::class, $migrator);

    $report = implode("\n", $migrator->run([$node->id()]));
    $this->assertStringContainsString('primary image from the hero photo ' . $photo->id(), $report);
    $this->assertStringContainsString('banner text: Kids paddle on Petrie Island.', $report);
    $this->assertStringContainsString('primary button: Choose a camp -> internal:#camps', $report);
    $this->assertStringContainsString('secondary button: Contact us -> internal:/node/5', $report);
    $this->assertStringContainsString('H1 matches the title.', $report);
    $this->assertStringContainsString('fr: no hero section', $report);
    $this->assertStringContainsString('Dry run: nothing saved.', $report);
    $stored = Node::load($node->id());
    $this->assertEmpty($stored->get('field_banner')->value);
    $this->assertStringContainsString('picc-hero', $stored->get('body')->value);
    $revisions = $this->revisionCount($node->id());

    $report = implode("\n", $migrator->run([$node->id()], TRUE));
    $this->assertStringContainsString('saved.', $report);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $stored = Node::load($node->id());
    $this->assertSame(1, (int) $stored->get('field_banner')->value);
    $this->assertSame((int) $photo->id(), (int) $stored->get('field_page_primary_image')->target_id);
    $this->assertSame('Kids paddle on Petrie Island.', $stored->get('field_banner_text')->value);
    $this->assertSame('internal:#camps', $stored->get('field_banner_primary')->uri);
    $this->assertSame('Choose a camp', $stored->get('field_banner_primary')->title);
    $this->assertSame('internal:/node/5', $stored->get('field_banner_secondary')->uri);
    $body = $stored->get('body')->value;
    $this->assertStringNotContainsString('picc-hero', $body);
    $this->assertStringStartsWith('<section class="picc-section" id="camps">', $body);
    $this->assertSame('Search text.', $stored->get('body')->summary);
    $this->assertSame($revisions + 1, $this->revisionCount($node->id()));
    $this->assertStringContainsString('banner page title', $stored->getRevisionLogMessage());

    // The French copy shares the box and image, keeps its body, and has no
    // banner text of its own (the summary shows).
    $fr = $stored->getTranslation('fr');
    $this->assertSame(1, (int) $fr->get('field_banner')->value);
    $this->assertSame('<p>Bonjour</p>', $fr->get('body')->value);
    $this->assertTrue($fr->get('field_banner_text')->isEmpty());

    // A second run finds nothing to move.
    $report = implode("\n", $migrator->run([$node->id()]));
    $this->assertStringContainsString('en: no hero section in the body', $report);
  }

  /**
   * An existing primary image wins over the hero photo.
   */
  public function testExistingImage(): void {
    $photo = Media::create(['bundle' => 'image', 'name' => 'Hero']);
    $photo->save();
    $share = Media::create(['bundle' => 'image', 'name' => 'Share']);
    $share->save();
    $node = $this->heroPage($photo, $share);
    $migrator = $this->container->get('picc_ext.banner_migrator');
    $report = implode("\n", $migrator->run([$node->id()]));
    $this->assertStringContainsString('keeps primary image ' . $share->id() . ' (drops hero photo ' . $photo->id() . ')', $report);
    $migrator->run([$node->id()], TRUE);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame((int) $share->id(), (int) Node::load($node->id())->get('field_page_primary_image')->target_id);
  }

  /**
   * A hero with content no field takes is refused, unless forced.
   */
  public function testUnexpectedContent(): void {
    $photo = Media::create(['bundle' => 'image', 'name' => 'Hero']);
    $photo->save();
    $node = $this->heroPage($photo);
    $body = $node->get('body')->first()->getValue();
    $body['value'] = str_replace('<p class="picc-actions">', '<p>Registration opens soon.</p><p class="picc-actions">', $body['value']);
    $body['value'] = str_replace('Kids paddle on', 'Kids <strong>paddle</strong> on', $body['value']);
    $node->set('body', $body)->save();
    $migrator = $this->container->get('picc_ext.banner_migrator');

    $report = implode("\n", $migrator->run([$node->id()], TRUE));
    $this->assertStringContainsString('not moved: unexpected content in hero: <strong> inside lead, <p>', $report);
    $this->assertStringContainsString('skipped. Fix the hero by hand', $report);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $stored = Node::load($node->id());
    $this->assertEmpty($stored->get('field_banner')->value);
    $this->assertStringContainsString('picc-hero', $stored->get('body')->value);

    $report = implode("\n", $migrator->run([$node->id()], TRUE, TRUE));
    $this->assertStringContainsString('moving anyway (--force)', $report);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $stored = Node::load($node->id());
    $this->assertSame(1, (int) $stored->get('field_banner')->value);
    $this->assertStringNotContainsString('picc-hero', $stored->get('body')->value);
  }

  /**
   * With no IDs it finds every page with a hero, whatever its node ID.
   */
  public function testFindsHeroPages(): void {
    $photo = Media::create(['bundle' => 'image', 'name' => 'Hero']);
    $photo->save();
    $plain = Node::create(['type' => 'page', 'title' => 'Plain', 'body' => ['value' => '<p>No hero here.</p>', 'format' => 'full_html']]);
    $plain->save();
    $hero = $this->heroPage($photo);
    $migrator = $this->container->get('picc_ext.banner_migrator');
    $this->assertSame([(int) $hero->id()], $migrator->findHeroNodes());

    $report = implode("\n", $migrator->run());
    $this->assertStringContainsString($hero->id() . ' en: banner text:', $report);
    $this->assertStringNotContainsString($plain->id() . ' en:', $report);

    $migrator->run(NULL, TRUE);
    $this->assertSame([], $migrator->findHeroNodes());
    $this->assertStringContainsString('No page has a hero section in its body.', implode("\n", $migrator->run()));
  }

  /**
   * Counts a node's revisions.
   */
  protected function revisionCount(int $nid): int {
    return (int) $this->container->get('database')->query('SELECT COUNT(*) FROM {node_revision} WHERE nid = :nid', [':nid' => $nid])->fetchField();
  }

  /**
   * Links to site pages are found by UUID, and a br between buttons drops.
   *
   * Node IDs differ between local and prod, so the href's /node/N can point
   * at the wrong page there. Linkit's data-entity-uuid doesn't.
   */
  public function testLinksByUuid(): void {
    $photo = Media::create(['bundle' => 'image', 'name' => 'Photo']);
    $photo->save();
    $target = Node::create(['type' => 'page', 'title' => 'Sprint']);
    $target->save();
    $node = Node::create([
      'type' => 'page',
      'title' => 'Camps',
      'body' => ['value' => '<section class="picc-hero"><drupal-media data-entity-type="media" data-entity-uuid="' . $photo->uuid() . '"></drupal-media><div class="picc-hero__body"><h1>Camps</h1>
<p class="picc-actions"><a class="btn" href="/node/999" data-entity-type="node" data-entity-uuid="' . $target->uuid() . '">Sprint</a><br>
<a class="btn btn-outline" href="/node/998" data-entity-type="node" data-entity-uuid="00000000-0000-0000-0000-000000000000">Gone</a></p></div></section>', 'format' => 'full_html'],
    ]);
    $node->save();
    $report = implode("\n", $this->container->get('picc_ext.banner_migrator')->run([(int) $node->id()], TRUE));
    $this->assertStringNotContainsString('unexpected', $report);
    $stored = Node::load($node->id());
    $this->assertSame('entity:node/' . $target->id(), $stored->get('field_banner_primary')->uri);
    // A UUID that matches nothing falls back to the href.
    $this->assertSame('internal:/node/998', $stored->get('field_banner_secondary')->uri);

    // A br anywhere else is content, so it's listed.
    $plan = $this->container->get('picc_ext.banner_migrator')->readHero('<section class="picc-hero"><div class="picc-hero__body"><h1>T<br>U</h1></div><br></section>');
    $this->assertSame(['<br> inside h1', '<br>'], $plan['unexpected']);
  }

}
