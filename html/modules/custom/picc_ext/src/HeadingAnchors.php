<?php

namespace Drupal\picc_ext;

use Drupal\Component\Transliteration\PhpTransliteration;
use Drupal\Component\Utility\Html;

/**
 * Gives every Heading 2 in body text an id, so links can point at it.
 *
 * The id is the heading's text as a slug: "Our camps" is "our-camps",
 * "Été à l'île" is "ete-a-l-ile". The same text always gives the same id,
 * so links stay good as long as the heading doesn't change.
 *
 * - An h2 that already has an id keeps it.
 * - An empty h2 gets no id.
 * - When a wrapper around the h2 already has the slug as its id (the
 *   sections on the camp parent guide), the h2 gets none: the link lands on
 *   the wrapper, and the page has no duplicate id.
 * - A slug some other element already uses gets -2, -3 and so on.
 *
 * Ids are unique within 1 text, not across the request, so the render
 * cache and render order never change them. Two texts on 1 page (a body
 * and an embedded block) could repeat an id: none do today.
 *
 * Used by the picc_heading_ids filter, the "On this page" list in the
 * theme, and the anchors markup converter.
 */
class HeadingAnchors {

  /**
   * Returns the id for a heading's text.
   */
  public static function slug(string $text, string $langcode = 'en'): string {
    $text = (new PhpTransliteration())->transliterate(trim($text), $langcode, '');
    $text = preg_replace('/[^a-z0-9]+/', '-', strtolower($text));
    return trim($text, '-');
  }

  /**
   * Adds the ids to the h2s in some HTML.
   *
   * @return array
   *   - html: the HTML with the ids. It's the same string when nothing
   *     changed.
   *   - headings: each linkable h2, in page order, as ['id' => …, 'text' =>
   *     …]. The id is the h2's own, or its wrapper's.
   */
  public static function process(string $html, string $langcode = 'en'): array {
    if (stripos($html, '<h2') === FALSE) {
      return ['html' => $html, 'headings' => []];
    }
    $dom = Html::load($html);
    $xpath = new \DOMXPath($dom);
    $used = [];
    foreach ($xpath->query('//*[@id]') as $element) {
      $used[$element->getAttribute('id')] = TRUE;
    }
    $headings = [];
    $changed = FALSE;
    foreach ($xpath->query('//h2') as $h2) {
      $text = static::text($h2);
      if ($h2->hasAttribute('id')) {
        $headings[] = ['id' => $h2->getAttribute('id'), 'text' => $text];
        continue;
      }
      $slug = static::slug($text, $langcode);
      if ($slug === '') {
        continue;
      }
      if (static::wrapperHas($h2, $slug)) {
        $headings[] = ['id' => $slug, 'text' => $text];
        continue;
      }
      $id = $slug;
      for ($n = 2; isset($used[$id]); $n++) {
        $id = $slug . '-' . $n;
      }
      $used[$id] = TRUE;
      $h2->setAttribute('id', $id);
      $changed = TRUE;
      $headings[] = ['id' => $id, 'text' => $text];
    }
    return [
      'html' => $changed ? Html::serialize($dom) : $html,
      'headings' => $headings,
    ];
  }

  /**
   * Lists the h2s that already have an anchor, for the "On this page" list.
   *
   * Reads filtered output and adds nothing: an h2 counts when it has an id,
   * or a wrapper has its slug as the id. An embedded block's text runs the
   * filter on its own, so its h2s have ids and are listed too.
   *
   * @return array
   *   ['id' => …, 'text' => …] per heading, in page order.
   */
  public static function headings(string $html, string $langcode = 'en'): array {
    if (stripos($html, '<h2') === FALSE) {
      return [];
    }
    $xpath = new \DOMXPath(Html::load($html));
    $headings = [];
    foreach ($xpath->query('//h2') as $h2) {
      $text = static::text($h2);
      if ($h2->hasAttribute('id')) {
        $headings[] = ['id' => $h2->getAttribute('id'), 'text' => $text];
      }
      elseif (($slug = static::slug($text, $langcode)) !== '' && static::wrapperHas($h2, $slug)) {
        $headings[] = ['id' => $slug, 'text' => $text];
      }
    }
    return $headings;
  }

  /**
   * Returns an element's text with its spaces tidied.
   */
  protected static function text(\DOMElement $element): string {
    return trim(preg_replace('/\s+/u', ' ', $element->textContent));
  }

  /**
   * Whether an element around this one has the id.
   */
  protected static function wrapperHas(\DOMElement $element, string $id): bool {
    for ($parent = $element->parentNode; $parent instanceof \DOMElement; $parent = $parent->parentNode) {
      if ($parent->getAttribute('id') === $id) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
