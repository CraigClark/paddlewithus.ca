<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\linkit\Utility\LinkitHelper;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a page with a banner page title needs a primary image.
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class BannerImageRequiredTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node', 'field', 'text', 'filter', 'file', 'image', 'media', 'link', 'linkit', 'path_alias', 'picc_ext'];

  /**
   * The image media type.
   */
  protected $mediaType;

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
    $this->installConfig(['image', 'media']);
    $this->mediaType = $this->createMediaType('image', ['id' => 'image']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    NodeType::create(['type' => 'story', 'name' => 'Story'])->save();
    FieldStorageConfig::create(['field_name' => 'field_banner', 'entity_type' => 'node', 'type' => 'boolean'])->save();
    FieldConfig::create(['field_name' => 'field_banner', 'entity_type' => 'node', 'bundle' => 'page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_page_primary_image', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'media']])->save();
    FieldConfig::create(['field_name' => 'field_page_primary_image', 'entity_type' => 'node', 'bundle' => 'page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_banner_primary', 'entity_type' => 'node', 'type' => 'link'])->save();
    FieldConfig::create(['field_name' => 'field_banner_primary', 'entity_type' => 'node', 'bundle' => 'page', 'settings' => ['link_type' => 17, 'title' => 2]])->save();
  }

  /**
   * Renders a button's URL help as plain markup.
   */
  protected function description(array $element): string {
    $description = $element['uri']['#description'];
    return (string) (is_array($description) ? $this->container->get('renderer')->renderInIsolation($description) : $description);
  }

  /**
   * Returns the violation messages keyed by property path.
   */
  protected function violations(Node $node): array {
    $out = [];
    foreach ($node->validate() as $violation) {
      $out[$violation->getPropertyPath()][] = (string) $violation->getMessage();
    }
    return $out;
  }

  /**
   * Checked without an image fails on the image field. The rest pass.
   */
  public function testConstraint(): void {
    $page = Node::create(['type' => 'page', 'title' => 'Camps', 'field_banner' => 1]);
    $violations = $this->violations($page);
    $this->assertArrayHasKey('field_page_primary_image', $violations);
    $this->assertStringContainsString('Add a primary image to show a banner', $violations['field_page_primary_image'][0]);

    $media = Media::create(['bundle' => 'image', 'name' => 'Photo']);
    $media->save();
    $page->set('field_page_primary_image', $media);
    $this->assertSame([], $this->violations($page));

    $page = Node::create(['type' => 'page', 'title' => 'Plain', 'field_banner' => 0]);
    $this->assertSame([], $this->violations($page));

    // A bundle without the fields isn't checked.
    $story = Node::create(['type' => 'story', 'title' => 'News']);
    $this->assertSame([], $this->violations($story));
  }

  /**
   * A button can jump to a section: "#camps" saves through linkit.
   */
  public function testFragmentButton(): void {
    $uri = LinkitHelper::uriFromUserInput('#camps');
    $this->assertSame('internal:#camps', $uri);
    $media = Media::create(['bundle' => 'image', 'name' => 'Photo']);
    $media->save();
    $page = Node::create([
      'type' => 'page',
      'title' => 'Camps',
      'field_banner' => 1,
      'field_page_primary_image' => $media,
      'field_banner_primary' => ['uri' => $uri, 'title' => 'Choose a camp'],
    ]);
    $this->assertSame([], $this->violations($page));
    $this->assertSame('#camps', $page->get('field_banner_primary')->first()->getUrl()->toString());
  }

  /**
   * The button's URL help is plain and names the page it points to.
   */
  public function testButtonHelp(): void {
    $this->setUpCurrentUser([], ['access content']);
    $target = Node::create(['type' => 'story', 'title' => 'Summer camps in Orléans', 'status' => 1]);
    $target->save();
    $page = Node::create(['type' => 'page', 'title' => 'Camps', 'field_banner_primary' => ['uri' => 'entity:node/' . $target->id(), 'title' => 'Go']]);
    $element = ['uri' => ['#description' => 'Start typing to find content or paste a URL and click on the suggestion below.']];
    $context = ['items' => $page->get('field_banner_primary'), 'delta' => 0];
    picc_ext_field_widget_single_element_linkit_form_alter($element, new FormState(), $context);
    $this->assertSame('Start typing a page or program name, then pick it from the list. Now links to: <em class="placeholder">Summer camps in Orléans</em>. To link to a heading on this page, type # and the heading in lowercase with hyphens, without accents or punctuation, for example #our-camps for "Our camps". Use the heading in this page\'s language. If someone renames or removes the heading, the page won\'t save until this link matches.', $this->description($element));
    $this->assertSame('before', $element['#description_display']);

    // An empty button: only the plain help.
    $page->set('field_banner_primary', []);
    $page->get('field_banner_primary')->appendItem();
    $element = ['uri' => ['#description' => 'x']];
    picc_ext_field_widget_single_element_linkit_form_alter($element, new FormState(), ['items' => $page->get('field_banner_primary'), 'delta' => 0]);
    $this->assertSame('Start typing a page or program name, then pick it from the list. To link to a heading on this page, type # and the heading in lowercase with hyphens, without accents or punctuation, for example #our-camps for "Our camps". Use the heading in this page\'s language. If someone renames or removes the heading, the page won\'t save until this link matches.', $this->description($element));

    // Other link fields keep linkit's text.
    FieldStorageConfig::create(['field_name' => 'field_other_link', 'entity_type' => 'node', 'type' => 'link'])->save();
    FieldConfig::create(['field_name' => 'field_other_link', 'entity_type' => 'node', 'bundle' => 'page'])->save();
    $page = Node::create(['type' => 'page', 'title' => 'X']);
    $element = ['uri' => ['#description' => 'linkit text']];
    picc_ext_field_widget_single_element_linkit_form_alter($element, new FormState(), ['items' => $page->get('field_other_link'), 'delta' => 0]);
    $this->assertSame('linkit text', $element['uri']['#description']);
  }

}
