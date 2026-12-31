<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\picc_ext\Markup\AnchorsConverter;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the anchors converter on real bodies (H15 row A).
 */
#[Group('picc_ext')]
class AnchorsConverterTest extends UnitTestCase {

  /**
   * The start of the camp parent guide (node 160), as stored.
   */
  const GUIDE = <<<'HTML'
<p class="picc-lead">Everything you need to know before your child's first day at camp.</p>

<div class="picc-with-toc">
  <nav class="picc-toc" aria-label="On this page">
    <p>On this page</p>
    <ul>
      <li><a href="#before-camp">Before camp</a></li>
      <li><a href="#drop-off-and-pick-up">Drop-off and pick-up</a></li>
    </ul>
  </nav>
  <div class="picc-toc-content">
    <section id="before-camp">
<h2>Before camp</h2>
<ol>
<li><a href="/node/163" data-entity-type="node" data-entity-uuid="f4a3bb38-a370-448c-ae2a-8f63227fed3c" data-entity-substitution="canonical">Register online</a>.</li>
</ol>
    </section>
    <section id="drop-off-and-pick-up">
<h2>Drop-off and pick-up</h2>
<p>See <a href="#before-camp">Before camp</a>.</p>
    </section>
  </div>
</div>
HTML;

  /**
   * 2 sections of the summer camps page (node 159), as stored.
   */
  const CAMPS = <<<'HTML'
<section class="picc-section" id="how-to-register">
  <h2>How to register</h2>
  <p>Summer 2027 registration opens January 11, 2027. <a href="#camps">See the camps</a>.</p>
</section>
<section class="picc-section" id="camps">
  <h2>Our camps</h2>
  <p class="picc-lead">Day camps of 1 or 2 weeks for ages 7 to 13.</p>
  <p><a href="#nowhere">Old link</a></p>
</section>
HTML;

  /**
   * The hand-built list goes, its wrappers are unwrapped, links stay.
   */
  public function testGuide(): void {
    $result = AnchorsConverter::convert(static::GUIDE);
    $this->assertTrue($result['toc']);
    $this->assertStringNotContainsString('<nav', $result['html']);
    $this->assertStringNotContainsString('picc-with-toc', $result['html']);
    $this->assertStringNotContainsString('picc-toc-content', $result['html']);
    $this->assertStringStartsWith('<p class="picc-lead">', $result['html']);
    // The sections and their ids stay. The ids match the headings already.
    $this->assertStringContainsString('<section id="before-camp">', $result['html']);
    $this->assertStringContainsString('<p>See <a href="#before-camp">Before camp</a>.</p>', $result['html']);
    $this->assertStringContainsString('data-entity-uuid="f4a3bb38-a370-448c-ae2a-8f63227fed3c"', $result['html']);
    $this->assertSame([], $result['map']);
    $this->assertSame(['before-camp', 'drop-off-and-pick-up'], $result['ids']);
    $this->assertSame([], $result['missing']);
    // Stored h2s get no ids: the filter adds them at render.
    $this->assertStringContainsString('<h2>Before camp</h2>', $result['html']);

    $again = AnchorsConverter::convert($result['html']);
    $this->assertFalse($again['toc']);
    $this->assertSame($result['html'], $again['html']);
  }

  /**
   * Links to a wrapper id point at its first heading's anchor.
   */
  public function testCamps(): void {
    $result = AnchorsConverter::convert(static::CAMPS);
    $this->assertSame(['camps' => 'our-camps'], $result['map']);
    $this->assertStringContainsString('<a href="#our-camps">See the camps</a>', $result['html']);
    // The wrapper keeps its id, so old bookmarks still land.
    $this->assertStringContainsString('<section class="picc-section" id="camps">', $result['html']);
    $this->assertFalse($result['toc']);
    $this->assertSame(['how-to-register', 'camps'], $result['ids']);
    $this->assertSame(['#nowhere'], $result['missing']);
    $this->assertContains('our-camps', $result['targets']);
    $this->assertContains('how-to-register', $result['targets']);

    $again = AnchorsConverter::convert($result['html']);
    $this->assertSame($result['html'], $again['html']);

    // The banner button on 159 uses the same map.
    $this->assertSame('internal:#our-camps', AnchorsConverter::mapUri('internal:#camps', $result['map']));
    $this->assertSame('internal:#our-camps', AnchorsConverter::mapUri('internal:#our-camps', $result['map']));
    $this->assertSame('entity:node/163', AnchorsConverter::mapUri('entity:node/163', $result['map']));
  }

  /**
   * A body with nothing to convert comes back as it was.
   */
  public function testNothing(): void {
    $html = "<p>Just text</p>\n<ul><li>1</li></ul>";
    $this->assertSame($html, AnchorsConverter::convert($html)['html']);
  }

}
