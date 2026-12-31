<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\picc_ext\HeadingAnchors;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the heading ids and the list they make.
 */
#[Group('picc_ext')]
class HeadingAnchorsTest extends UnitTestCase {

  /**
   * Slugs are plain letters, numbers and hyphens, also from French.
   */
  public function testSlug(): void {
    $this->assertSame('our-camps', HeadingAnchors::slug('Our camps'));
    $this->assertSame('loved-camp-try-racing', HeadingAnchors::slug('Loved camp? Try racing'));
    $this->assertSame('ete-a-l-ile', HeadingAnchors::slug("Été à l'île", 'fr'));
    $this->assertSame('canoe-p-tit-ado-et-regatta-ready', HeadingAnchors::slug("Canoë P'tit Ado et Regatta Ready", 'fr'));
    $this->assertSame('ages-4-to-8', HeadingAnchors::slug('  Ages 4 to 8 '));
    $this->assertSame('', HeadingAnchors::slug(' ? '));
  }

  /**
   * Every h2 gets an id, unique in the text, with stored ids kept.
   */
  public function testProcess(): void {
    $html = '<h2>Our camps</h2><p>Text</p><h2 id="kept">Language</h2><h2>Our <em>camps</em></h2><h2> </h2><h2>Our camps</h2><p id="weather">x</p><h2>Weather</h2><h3>Not this</h3>';
    $result = HeadingAnchors::process($html);
    $this->assertStringContainsString('<h2 id="our-camps">Our camps</h2>', $result['html']);
    $this->assertStringContainsString('<h2 id="kept">Language</h2>', $result['html']);
    $this->assertStringContainsString('<h2 id="our-camps-2">Our <em>camps</em></h2>', $result['html']);
    $this->assertStringContainsString('<h2 id="our-camps-3">Our camps</h2>', $result['html']);
    // An empty heading has no id. An id used elsewhere gets a number.
    $this->assertStringContainsString('<h2> </h2>', $result['html']);
    $this->assertStringContainsString('<h2 id="weather-2">Weather</h2>', $result['html']);
    $this->assertStringContainsString('<h3>Not this</h3>', $result['html']);
    $this->assertSame([
      ['id' => 'our-camps', 'text' => 'Our camps'],
      ['id' => 'kept', 'text' => 'Language'],
      ['id' => 'our-camps-2', 'text' => 'Our camps'],
      ['id' => 'our-camps-3', 'text' => 'Our camps'],
      ['id' => 'weather-2', 'text' => 'Weather'],
    ], $result['headings']);

    // The same text always gives the same ids, and a second pass adds none.
    $this->assertSame($result['html'], HeadingAnchors::process($html)['html']);
    $this->assertSame($result['html'], HeadingAnchors::process($result['html'])['html']);
    // Nothing to do: the same string back.
    $this->assertSame('<p>No headings</p>', HeadingAnchors::process('<p>No headings</p>')['html']);
  }

  /**
   * A wrapper that already has the slug keeps the anchor, with no duplicate.
   */
  public function testWrapperAnchor(): void {
    $html = '<section id="before-camp"><h2>Before camp</h2></section><section id="camps"><h2>Our camps</h2></section>';
    $result = HeadingAnchors::process($html);
    $this->assertStringContainsString('<section id="before-camp"><h2>Before camp</h2></section>', $result['html']);
    $this->assertStringContainsString('<section id="camps"><h2 id="our-camps">Our camps</h2></section>', $result['html']);
    $this->assertSame(['before-camp', 'our-camps'], array_column($result['headings'], 'id'));
  }

  /**
   * The list reads anchors from filtered output and adds none.
   */
  public function testHeadings(): void {
    $filtered = HeadingAnchors::process('<section id="before-camp"><h2>Before camp</h2></section><h2>Été à l\'île</h2>', 'fr')['html'];
    // An h2 the filter didn't anchor (added after it) isn't listed.
    $filtered .= '<div class="block"><h2>Embedded</h2></div>';
    $this->assertSame([
      ['id' => 'before-camp', 'text' => 'Before camp'],
      ['id' => 'ete-a-l-ile', 'text' => "Été à l'île"],
    ], HeadingAnchors::headings($filtered, 'fr'));
    $this->assertSame([], HeadingAnchors::headings('<p>None</p>'));
  }

}
