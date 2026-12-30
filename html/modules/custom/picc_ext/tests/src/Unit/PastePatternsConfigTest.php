<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks that pasting a content pattern into Full HTML keeps its classes.
 *
 * The paste filter (ckeditor5_paste_filter) runs its rules on every paste.
 * Its class rule used to strip every class, so a band, callout or FAQ copied
 * from another page lost its layout. It now keeps the site's own classes
 * (picc-* and btn) and still strips Word's (MsoNormal and the like). The
 * underline rule used to match <ul> too, so pasted lists lost their opening
 * tag.
 *
 * The rules run in the browser as JavaScript regular expressions with the
 * flags "gimsu". This test runs them the same way in PCRE, in weight order.
 */
#[Group('picc_ext')]
class PastePatternsConfigTest extends UnitTestCase {

  /**
   * Pasted HTML and what the editor should get.
   */
  public static function pasteProvider(): array {
    return [
      'band' => [
        '<section class="picc-band picc-band--green"><h2>Camp in French</h2><p><a class="btn btn-primary" href="/en/program/canoe-ptit-ado">See dates</a></p></section>',
        '<section class="picc-band picc-band--green"><h2>Camp in French</h2><p><a class="btn btn-primary" href="/en/program/canoe-ptit-ado">See dates</a></p></section>',
      ],
      'callout with an outline button' => [
        '<div class="picc-callout"><p>Text</p><p><a class="btn btn-outline btn-primary" href="/en/sprint">Join</a></p></div>',
        '<div class="picc-callout"><p>Text</p><p><a class="btn btn-outline btn-primary" href="/en/sprint">Join</a></p></div>',
      ],
      'white button on a dark background' => [
        '<p><a class="btn" href="/en/summer-camps">Choose a camp</a></p>',
        '<p><a class="btn" href="/en/summer-camps">Choose a camp</a></p>',
      ],
      'split with a timeline' => [
        '<section class="picc-split"><div><dl class="picc-timeline"><dt>8 am</dt><dd>Check-in</dd></dl></div></section>',
        '<section class="picc-split"><div><dl class="picc-timeline"><dt>8 am</dt><dd>Check-in</dd></dl></div></section>',
      ],
      'faq' => [
        '<div class="picc-faq"><details><summary>Question?</summary><p>Answer.</p></details></div>',
        '<div class="picc-faq"><details><summary>Question?</summary><p>Answer.</p></details></div>',
      ],
      'link list' => [
        '<ul class="picc-links"><li><a href="/en/how-to-register"><strong>See every step</strong> Accounts and fees.</a></li></ul>',
        '<ul class="picc-links"><li><a href="/en/how-to-register"><strong>See every step</strong> Accounts and fees.</a></li></ul>',
      ],
      'plain bulleted list' => [
        '<ul><li>One</li><li>Two</li></ul>',
        '<ul><li>One</li><li>Two</li></ul>',
      ],
      'underline' => [
        '<p><u>Text</u> and <u class="x">more</u></p>',
        '<p>Text and more</p>',
      ],
      'word paragraph' => [
        '<p class="MsoNormal" style="margin:0">Hello</p>',
        '<p>Hello</p>',
      ],
      'word list paragraph' => [
        '<p class="MsoListParagraphCxSpFirst">Item</p>',
        '<p>Item</p>',
      ],
      'class that only looks like a button' => [
        '<p class="buttonish">Text</p>',
        '<p>Text</p>',
      ],
    ];
  }

  /**
   * The editor's paste rules keep pattern classes and strip the rest.
   */
  #[DataProvider('pasteProvider')]
  public function testPaste(string $pasted, string $expected): void {
    $this->assertSame($expected, $this->paste($pasted));
  }

  /**
   * Runs the Full HTML paste rules on some HTML, as the browser does.
   */
  protected function paste(string $html): string {
    $sync = dirname(__DIR__, 7) . '/config/sync';
    $editor = Yaml::decode(file_get_contents("$sync/editor.editor.full_html.yml"));
    $filters = $editor['settings']['plugins']['ckeditor5_paste_filter_pasteFilter'];
    $this->assertTrue($filters['enabled']);
    $rules = array_filter($filters['filters'], fn($rule) => $rule['enabled']);
    usort($rules, fn($a, $b) => $a['weight'] <=> $b['weight']);
    foreach ($rules as $rule) {
      // JavaScript writes code points as \uXXXX, PCRE as \x{XXXX}.
      $pattern = preg_replace('/\\\\u([0-9a-fA-F]{4})/', '\\x{$1}', $rule['search']);
      // JavaScript's $1 means the same as PCRE's ${1}.
      $replace = preg_replace('/\$(\d)/', '\${$1}', $rule['replace']);
      $result = preg_replace('~' . str_replace('~', '\~', $pattern) . '~imsu', $replace, $html);
      $this->assertNotNull($result, "The paste rule '{$rule['description']}' compiles");
      $html = $result;
    }
    return $html;
  }

}
