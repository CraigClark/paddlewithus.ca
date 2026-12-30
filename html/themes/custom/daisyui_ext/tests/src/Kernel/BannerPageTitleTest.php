<?php

namespace Drupal\Tests\daisyui_ext\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Render\Markup;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Tests the banner page title: the preprocess and the banner component.
 */
#[Group('daisyui_ext')]
#[RunTestsInSeparateProcesses]
class BannerPageTitleTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node', 'field', 'text', 'filter', 'file', 'image', 'media', 'link', 'path_alias', 'block', 'block_content'];

  /**
   * {@inheritdoc}
   *
   * The test's own body field skips the text module's per-type defaults.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * The banner photo.
   */
  protected Media $media;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('path_alias');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'image', 'media', 'node', 'filter']);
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
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'page', 'settings' => $type === 'link' ? ['link_type' => 17, 'title' => 2] : []])->save();
    }
    $this->setUpCurrentUser([], ['view media', 'access content']);
    $this->media = Media::create(['bundle' => 'image', 'name' => 'Photo']);
    $this->media->save();
    require_once $this->root . '/themes/custom/daisyui_ext/daisyui_ext.theme';
  }

  /**
   * Creates a page with a banner.
   */
  protected function page(array $values = []): Node {
    $node = Node::create($values + [
      'type' => 'page',
      'title' => 'Summer camps in Orléans',
      'body' => ['value' => '<p>Body</p>', 'summary' => 'The search summary.', 'format' => 'plain_text'],
      'field_banner' => 1,
      'field_page_primary_image' => $this->media,
      'field_banner_text' => 'Kids paddle on Petrie Island.',
      'field_banner_primary' => ['uri' => 'internal:#camps', 'title' => 'Choose a camp'],
      'field_banner_secondary' => ['uri' => 'https://example.com/map', 'title' => 'Find us'],
    ]);
    $node->save();
    return $node;
  }

  /**
   * Runs the page_title preprocess as if on the node's page.
   */
  protected function preprocess(Node $node, bool $preview = FALSE): array {
    $request = Request::create('/node/' . $node->id());
    if ($preview) {
      $request->attributes->set('_route', 'entity.node.preview');
      $request->attributes->set('_route_object', new Route('/node/preview/{node_preview}/{view_mode_id}'));
      $request->attributes->set('node_preview', $node);
      $request->attributes->set('view_mode_id', 'full');
      $request->attributes->set('_raw_variables', new InputBag(['node_preview' => $node->uuid(), 'view_mode_id' => 'full']));
    }
    else {
      $request->attributes->set('_route', 'entity.node.canonical');
      $request->attributes->set('_route_object', new Route('/node/{node}'));
      $request->attributes->set('node', $node);
      $request->attributes->set('_raw_variables', new InputBag(['node' => $node->id()]));
    }
    $this->container->get('request_stack')->push($request);
    $variables = ['title' => $node->label()];
    daisyui_ext_preprocess_page_title($variables);
    $this->container->get('request_stack')->pop();
    return $variables;
  }

  /**
   * The box on: banner props, the image, buttons as strings, cache tags.
   */
  public function testBanner(): void {
    $variables = $this->preprocess($this->page());
    $banner = $variables['banner'];
    $this->assertSame('Summer camps in Orléans', $banner['title']);
    $this->assertSame('Kids paddle on Petrie Island.', $banner['text']);
    $this->assertSame('hero', $banner['image']['#view_mode']);
    $this->assertSame(['url' => '#camps', 'text' => 'Choose a camp'], $banner['primary']);
    $this->assertSame(['url' => 'https://example.com/map', 'text' => 'Find us'], $banner['secondary']);
    $this->assertContains('media:' . $this->media->id(), $variables['#cache']['tags']);
    $this->assertContains('node:1', $variables['#cache']['tags']);

    // No banner text: the summary. A button without text doesn't show.
    $variables = $this->preprocess($this->page(['field_banner_text' => '', 'field_banner_secondary' => ['uri' => 'internal:#x', 'title' => '']]));
    $this->assertSame('The search summary.', $variables['banner']['text']);
    $this->assertArrayNotHasKey('secondary', $variables['banner']);
  }

  /**
   * Preview shows the banner from the unsaved node.
   */
  public function testPreview(): void {
    $node = Node::create([
      'type' => 'page',
      'title' => 'Not saved yet',
      'field_banner' => 1,
      'field_page_primary_image' => $this->media,
      'field_banner_text' => 'Preview text.',
    ]);
    $variables = $this->preprocess($node, TRUE);
    $this->assertSame('Not saved yet', $variables['banner']['title']);
    $this->assertSame('Preview text.', $variables['banner']['text']);
  }

  /**
   * The box off, or no image: the regular title, stored text ignored.
   */
  public function testNoBanner(): void {
    $variables = $this->preprocess($this->page(['field_banner' => 0]));
    $this->assertArrayNotHasKey('banner', $variables);
    $this->assertSame('Summer camps in Orléans', $variables['title']);

    $variables = $this->preprocess($this->page(['field_page_primary_image' => NULL]));
    $this->assertArrayNotHasKey('banner', $variables);
    $this->assertSame('Summer camps in Orléans', $variables['title']);

    // An unpublished photo: no banner, but the media tag stays, so
    // publishing it again updates the cached title.
    $hidden = Media::create(['bundle' => 'image', 'name' => 'Hidden', 'status' => 0]);
    $hidden->save();
    $variables = $this->preprocess($this->page(['field_page_primary_image' => $hidden]));
    $this->assertArrayNotHasKey('banner', $variables);
    $this->assertContains('media:' . $hidden->id(), $variables['#cache']['tags']);

    // A body hero still hides the title until the migration has run.
    $variables = $this->preprocess($this->page(['field_banner' => 0, 'body' => ['value' => '<section class="picc-hero"><h1>T</h1></section>', 'format' => 'plain_text']]));
    $this->assertNull($variables['title']);
  }

  /**
   * The component prints 1 h1, and buttons only when set.
   */
  public function testComponent(): void {
    // Installing the theme needs ui_patterns and friends, so this renders
    // the component's template directly, with its props as variables.
    $dir = $this->root . '/themes/custom/daisyui_ext/components/banner';
    $definition = Yaml::decode(file_get_contents("$dir/banner.component.yml"));
    $this->assertSame(['title'], $definition['props']['required']);
    $this->assertSame(['title', 'eyebrow', 'text', 'primary', 'secondary', 'heading_level'], array_keys($definition['props']['properties']));
    $this->assertSame(['image'], array_keys($definition['slots']));
    $template = file_get_contents("$dir/banner.twig");
    $render = function (array $props) use ($template): string {
      $element = [
        '#type' => 'inline_template',
        '#template' => $template,
        '#context' => $props + ['image' => ['#markup' => Markup::create('<picture></picture>')]],
      ];
      return (string) $this->container->get('renderer')->renderInIsolation($element);
    };
    $html = $render([
      'title' => 'Camps',
      'text' => 'Kids paddle.',
      'primary' => ['url' => '#camps', 'text' => 'Choose a camp'],
      'secondary' => ['url' => '/en/contact', 'text' => 'Contact us'],
    ]);
    $this->assertSame(1, substr_count($html, '<h1'));
    $this->assertStringContainsString('<section class="picc-hero picc-banner">', $html);
    $this->assertStringContainsString('<picture></picture>', $html);
    $this->assertStringContainsString('<p class="picc-lead">Kids paddle.</p>', $html);
    $this->assertStringContainsString('<a class="btn" href="#camps">Choose a camp</a>', $html);
    $this->assertStringContainsString('<a class="btn btn-outline" href="/en/contact">Contact us</a>', $html);

    $this->assertStringNotContainsString('picc-eyebrow', $html);

    $html = $render(['title' => 'Camps', 'eyebrow' => 'Petrie Island Canoe Club']);
    $this->assertMatchesRegularExpression('#<p class="picc-eyebrow">Petrie Island Canoe Club</p>\s*<h1>Camps</h1>#', $html);

    $html = $render(['title' => 'Camps']);
    $this->assertSame(1, substr_count($html, '<h1'));
    $this->assertStringNotContainsString('picc-lead', $html);
    $this->assertStringNotContainsString('picc-actions', $html);
    $this->assertStringNotContainsString('class="btn', $html);
  }

  /**
   * A Banner block renders through the banner component, as the H1.
   */
  public function testBannerBlock(): void {
    $this->installEntitySchema('block_content');
    BlockContentType::create(['id' => 'banner', 'label' => 'Banner'])->save();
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
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'block_content', 'bundle' => 'banner', 'settings' => $type === 'link' ? ['link_type' => 17, 'title' => 2] : []])->save();
    }
    $block = BlockContent::create([
      'type' => 'banner',
      'info' => 'Home hero',
      'field_banner_eyebrow' => 'Petrie Island Canoe Club, Ottawa',
      'field_banner_title' => 'Paddling in Orléans',
      'field_banner_text' => 'Kids start in camp.',
      'field_banner_image' => $this->media,
      'field_banner_primary' => ['uri' => 'internal:#camps', 'title' => 'Find a summer camp'],
    ]);
    $block->save();

    $variables = ['elements' => ['#id' => 'daisyui_ext_home_hero'], 'content' => ['#block_content' => $block, '#cache' => ['tags' => ['block_view']]]];
    daisyui_ext_preprocess_block($variables);
    $content = $variables['content'];
    $this->assertSame('daisyui_ext:banner', $content['#component']);
    // The block description is an admin label: the title field is the H1.
    $this->assertSame('Paddling in Orléans', $content['#props']['title']);
    $this->assertSame('Petrie Island Canoe Club, Ottawa', $content['#props']['eyebrow']);
    $this->assertSame('Kids start in camp.', $content['#props']['text']);
    $this->assertSame(1, $content['#props']['heading_level']);
    $this->assertSame(['url' => '#camps', 'text' => 'Find a summer camp'], $content['#props']['primary']);
    $this->assertArrayNotHasKey('secondary', $content['#props']);
    $this->assertSame('media', $content['#slots']['image']['#media']->getEntityTypeId());
    foreach (['block_view', 'block_content:' . $block->id(), 'media:' . $this->media->id()] as $tag) {
      $this->assertContains($tag, $content['#cache']['tags']);
    }

    // Rendered: the eyebrow, then the only H1.
    $template = file_get_contents($this->root . '/themes/custom/daisyui_ext/components/banner/banner.twig');
    $element = [
      '#type' => 'inline_template',
      '#template' => $template,
      '#context' => $content['#props'] + ['image' => ['#markup' => Markup::create('<picture></picture>')]],
    ];
    $html = (string) $this->container->get('renderer')->renderInIsolation($element);
    $this->assertSame(1, substr_count($html, '<h1'));
    $this->assertMatchesRegularExpression('#<p class="picc-eyebrow">Petrie Island Canoe Club, Ottawa</p>\s*<h1>Paddling in Orléans</h1>#', $html);

    // No photo the visitor can see: no banner, but it updates when there is.
    $this->media->setUnpublished()->save();
    $this->container->get('entity_type.manager')->getAccessControlHandler('media')->resetCache();
    $variables = ['elements' => [], 'content' => ['#block_content' => BlockContent::load($block->id())]];
    daisyui_ext_preprocess_block($variables);
    $this->assertArrayNotHasKey('#component', $variables['content']);
    $this->assertContains('media:' . $this->media->id(), $variables['content']['#cache']['tags']);

    // Other blocks are left alone.
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    $basic = BlockContent::create(['type' => 'basic', 'info' => 'Other']);
    $variables = ['elements' => [], 'content' => ['#block_content' => $basic, '#markup' => 'x']];
    daisyui_ext_preprocess_block($variables);
    $this->assertSame('x', $variables['content']['#markup']);
  }

}
