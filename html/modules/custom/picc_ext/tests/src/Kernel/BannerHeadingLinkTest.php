<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a banner button's "#heading" link needs that heading.
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class BannerHeadingLinkTest extends KernelTestBase {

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
    $this->installEntitySchema('path_alias');
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $fields = [
      'body' => ['text_with_summary', 'Body'],
      'field_banner' => ['boolean', 'Show a banner at the top of the page'],
      'field_banner_primary' => ['link', 'Primary button'],
      'field_banner_secondary' => ['link', 'Secondary button'],
    ];
    foreach ($fields as $name => [$type, $label]) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => $type])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'page', 'label' => $label, 'translatable' => $name !== 'field_banner'])->save();
    }
  }

  /**
   * Returns the heading link violations, keyed by field.
   */
  protected function violations(Node $node): array {
    $out = [];
    foreach ($node->validate() as $violation) {
      // Only this constraint's: the link field's own checks use .0.uri.
      if (in_array($violation->getPropertyPath(), ['field_banner_primary', 'field_banner_secondary'], TRUE)) {
        $out[$violation->getPropertyPath()][] = strip_tags((string) $violation->getMessage());
      }
    }
    return $out;
  }

  /**
   * A page with a banner, a heading and 2 buttons.
   */
  protected function page(string $body, string $primary, string $secondary = 'entity:node/1', bool $banner = TRUE): Node {
    return Node::create([
      'type' => 'page',
      'title' => 'Summer camps',
      'field_banner' => $banner,
      'body' => ['value' => $body, 'format' => 'full_html'],
      'field_banner_primary' => ['uri' => $primary, 'title' => 'Choose a camp'],
      'field_banner_secondary' => ['uri' => $secondary, 'title' => 'Contact us'],
    ]);
  }

  /**
   * A heading that's there passes. A renamed one stops the save.
   */
  public function testHeadingLink(): void {
    $this->assertSame([], $this->violations($this->page('<h2>Our camps</h2>', 'internal:#our-camps')));
    // A wrapper id is a target too.
    $this->assertSame([], $this->violations($this->page('<section id="camps"><h2>Our camps</h2></section>', 'internal:#camps')));

    $renamed = $this->page('<h2>Our 2027 camps</h2>', 'internal:#our-camps', 'internal:#gone');
    $this->assertSame([
      'field_banner_primary' => ['The "Primary button" links to #our-camps, but no Heading 2 on this page has that link now. If you renamed or removed that heading, change the button link to match.'],
      'field_banner_secondary' => ['The "Secondary button" links to #gone, but no Heading 2 on this page has that link now. If you renamed or removed that heading, change the button link to match.'],
    ], $this->violations($renamed));

    // Other links aren't checked.
    $this->assertSame([], $this->violations($this->page('<p>No headings</p>', 'entity:node/5', 'https://example.com/#x')));
    $this->assertSame([], $this->violations($this->page('<p>No headings</p>', 'internal:/node/5')));
  }

  /**
   * With the banner off, the buttons don't show, so they aren't checked.
   */
  public function testBannerOff(): void {
    $this->assertSame([], $this->violations($this->page('<h2>Our 2027 camps</h2>', 'internal:#our-camps', 'internal:#gone', FALSE)));
  }

  /**
   * Each language checks its own body.
   */
  public function testFrench(): void {
    $node = $this->page('<h2>Our camps</h2>', 'internal:#our-camps');
    $node->save();
    $french = $node->addTranslation('fr', [
      'title' => 'Camps d’été',
      'body' => ['value' => '<h2>Nos camps</h2>', 'format' => 'full_html'],
      'field_banner_primary' => ['uri' => 'internal:#nos-camps', 'title' => 'Choisir un camp'],
    ]);
    $this->assertSame([], $this->violations($french));
    // The English link on the French page has no target there.
    $french->set('field_banner_primary', ['uri' => 'internal:#our-camps', 'title' => 'Choisir un camp']);
    $this->assertArrayHasKey('field_banner_primary', $this->violations($french));
    // An English-only heading left in the French body still counts.
    $french->set('body', ['value' => '<h2>Our camps</h2>', 'format' => 'full_html']);
    $this->assertSame([], $this->violations($french));
  }

}
