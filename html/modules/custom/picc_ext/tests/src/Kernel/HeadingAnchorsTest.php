<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\Core\Render\RenderContext;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the heading ids filter and the anchors markup migration (H15 row A).
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class HeadingAnchorsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node', 'field', 'text', 'filter', 'link', 'language', 'path_alias', 'picc_ext'];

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
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
  }

  /**
   * The filter adds ids after "Limit allowed HTML", in the text's language.
   */
  public function testFilter(): void {
    // Like basic_html: h2 is allowed, with no attributes.
    FilterFormat::create([
      'format' => 'limited',
      'name' => 'Limited',
      'filters' => [
        'filter_html' => ['status' => TRUE, 'weight' => -10, 'settings' => ['allowed_html' => '<h2> <p> <a href>']],
        'picc_heading_ids' => ['status' => TRUE, 'weight' => 5],
      ],
    ])->save();
    $output = (string) check_markup('<h2>Été à l’île</h2><p><a href="#ete-a-l-ile">Up</a></p><h2 id="kept">Hi</h2>', 'limited', 'fr');
    $this->assertStringContainsString('<h2 id="ete-a-l-ile">Été à l’île</h2>', $output);
    // filter_html ran first, so the stored id is stripped, and the h2 gets
    // its slug.
    $this->assertStringContainsString('<h2 id="hi">Hi</h2>', $output);

    // Like full_html: no filter_html, and stored ids stay.
    FilterFormat::create([
      'format' => 'full',
      'name' => 'Full',
      'filters' => ['picc_heading_ids' => ['status' => TRUE, 'weight' => 5]],
    ])->save();
    $output = (string) check_markup('<h2 id="kept">Hi</h2><section id="our-camps"><h2>Our camps</h2></section>', 'full', 'en');
    $this->assertStringContainsString('<h2 id="kept">Hi</h2>', $output);
    $this->assertStringContainsString('<section id="our-camps"><h2>Our camps</h2></section>', $output);
  }

  /**
   * The dry run saves nothing. --apply converts every translation once.
   */
  public function testMigrateAnchors(): void {
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    foreach (['body' => 'text_with_summary', 'field_banner_primary' => 'link', 'field_show_toc' => 'boolean'] as $name => $type) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => $type])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'page', 'translatable' => $name !== 'field_show_toc'])->save();
    }
    $guide = '<p class="picc-lead">Lead</p><div class="picc-with-toc"><nav class="picc-toc" aria-label="On this page"><p>On this page</p><ul><li><a href="#before-camp">Before camp</a></li></ul></nav><div class="picc-toc-content"><section id="before-camp"><h2>Before camp</h2></section></div></div>';
    $camps = '<section class="picc-section" id="camps"><h2>Our camps</h2><p><a href="#camps">Up</a></p></section>';
    $guide_node = Node::create(['type' => 'page', 'title' => 'Guide', 'body' => ['value' => $guide, 'format' => 'full_html']]);
    $guide_node->save();
    $camps_node = Node::create([
      'type' => 'page',
      'title' => 'Camps',
      'body' => ['value' => $camps, 'format' => 'full_html'],
      'field_banner_primary' => ['uri' => 'internal:#camps', 'title' => 'Choose a camp'],
    ]);
    $camps_node->save();
    $camps_node->addTranslation('fr', [
      'title' => 'Camps FR',
      'body' => ['value' => '<section id="camps"><h2>Nos camps</h2></section>', 'format' => 'full_html'],
      'field_banner_primary' => ['uri' => 'internal:#camps', 'title' => 'Choisir'],
    ])->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $revisions = $storage->getQuery()->accessCheck(FALSE)->allRevisions()->count()->execute();
    $migrator = $this->container->get('picc_ext.markup_migrator');

    $this->assertSame(['Unknown pattern "x". Use one of: anchors.'], $migrator->run('x'));
    $report = implode("\n", $migrator->run('anchors'));
    $this->assertStringContainsString('node 1 en (Guide): the hand-built "On this page" list is removed', $report);
    $this->assertStringContainsString("node 1 en (Guide): \"Show 'On this page' list\" is turned on", $report);
    $this->assertStringContainsString('node 2 en (Camps): body links #camps become #our-camps', $report);
    $this->assertStringContainsString('node 2 en (Camps): field_banner_primary internal:#camps becomes internal:#our-camps', $report);
    // Each language gets its own heading's anchor.
    $this->assertStringContainsString('node 2 fr (Camps FR): field_banner_primary internal:#camps becomes internal:#nos-camps', $report);
    $this->assertStringContainsString('node 2 en (Camps): ids kept for links from outside the site: camps', $report);
    $this->assertStringContainsString('3 translations to change. Nothing saved: run again with --apply.', $report);
    $storage->resetCache();
    $this->assertSame($guide, $storage->load(1)->get('body')->value);
    $this->assertSame($revisions, $storage->getQuery()->accessCheck(FALSE)->allRevisions()->count()->execute());

    $this->assertStringContainsString('Saved 3 translations.', implode("\n", $migrator->run('anchors', TRUE)));
    $storage->resetCache();
    $guide_node = $storage->load(1);
    $this->assertSame('<p class="picc-lead">Lead</p><section id="before-camp"><h2>Before camp</h2></section>', $guide_node->get('body')->value);
    $this->assertSame(1, (int) $guide_node->get('field_show_toc')->value);
    $this->assertSame('Markup migration: anchors (refresh H15)', $guide_node->getRevisionLogMessage());
    $camps_node = $storage->load(2);
    $this->assertStringContainsString('<a href="#our-camps">Up</a>', $camps_node->get('body')->value);
    $this->assertSame('internal:#our-camps', $camps_node->get('field_banner_primary')->uri);
    $this->assertSame('internal:#nos-camps', $camps_node->getTranslation('fr')->get('field_banner_primary')->uri);

    // Idempotent.
    $report = $migrator->run('anchors');
    $this->assertSame('Nothing to change.', end($report));
  }

  /**
   * The theme's "On this page" list reads the filtered body.
   */
  public function testBodyToc(): void {
    require_once $this->root . '/themes/custom/daisyui_ext/daisyui_ext.theme';
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_show_toc', 'entity_type' => 'node', 'type' => 'boolean'])->save();
    FieldConfig::create(['field_name' => 'field_show_toc', 'entity_type' => 'node', 'bundle' => 'page'])->save();
    FilterFormat::create([
      'format' => 'full',
      'name' => 'Full',
      'filters' => ['picc_heading_ids' => ['status' => TRUE, 'weight' => 5]],
    ])->save();
    $node = Node::create(['type' => 'page', 'title' => 'Guide', 'field_show_toc' => TRUE]);
    $body = '<p class="picc-lead">Lead</p><section id="before-camp"><h2>Before camp</h2></section><h2>What to pack</h2><p>Text</p>';
    $variables = $this->bodyVariables($node, $body);
    $renderer = $this->container->get('renderer');
    $context = new RenderContext();
    $renderer->executeInRenderContext($context, function () use (&$variables) {
      _daisyui_ext_body_toc($variables);
    });
    // The body's cacheability reaches the field.
    $this->assertContains('config:filter.format.full', $context->pop()->getCacheTags());
    $html = (string) $renderer->renderInIsolation($variables['items'][0]['content']);
    $this->assertStringStartsWith('<p class="picc-lead">Lead</p><div class="picc-with-toc"><nav class="picc-toc" aria-label="On this page"><p>On this page</p><ul>', $html);
    $this->assertStringContainsString('<li><a href="#before-camp">Before camp</a></li><li><a href="#what-to-pack">What to pack</a></li></ul></nav><div class="picc-toc-content"><section id="before-camp">', $html);
    $this->assertStringContainsString('<h2 id="what-to-pack">What to pack</h2>', $html);
    $this->assertStringEndsWith('<p>Text</p></div></div>', $html);

    // Box off, or no headings: the body as it is.
    $node->set('field_show_toc', FALSE);
    $variables = $this->bodyVariables($node, $body);
    $before = $variables['items'][0]['content'];
    _daisyui_ext_body_toc($variables);
    $this->assertSame($before, $variables['items'][0]['content']);
    $node->set('field_show_toc', TRUE);
    $variables = $this->bodyVariables($node, '<p>No headings</p>');
    $renderer->executeInRenderContext(new RenderContext(), function () use (&$variables) {
      _daisyui_ext_body_toc($variables);
    });
    $this->assertSame('<p>No headings</p>', (string) $renderer->renderInIsolation($variables['items'][0]['content']));
  }

  /**
   * Field template variables for a page body.
   */
  protected function bodyVariables(Node $node, string $body): array {
    return [
      'element' => ['#object' => $node, '#view_mode' => 'full', '#field_name' => 'body', '#entity_type' => 'node', '#bundle' => 'page'],
      'items' => [['content' => ['#type' => 'processed_text', '#text' => $body, '#format' => 'full', '#langcode' => 'en']]],
    ];
  }

}
