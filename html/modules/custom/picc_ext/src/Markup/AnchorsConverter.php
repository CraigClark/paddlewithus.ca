<?php

namespace Drupal\picc_ext\Markup;

use Drupal\Component\Utility\Html;
use Drupal\picc_ext\HeadingAnchors;

/**
 * Points in-page links at heading ids, and drops the hand-built TOC.
 *
 * Refresh H15 row A. Links like href="#camps" pointed at an id on a wrapper
 * (a section). Each one now points at the anchor of the first Heading 2 in
 * that wrapper, the id the picc_heading_ids filter gives it ("#our-camps").
 * The wrapper keeps its id until row L, so old bookmarks still land.
 *
 * A hand-built "On this page" list (nav.picc-toc inside .picc-with-toc) is
 * removed and its wrappers unwrapped: the page's "Show 'On this page' list"
 * box builds it now.
 *
 * Pure: HTML in, HTML and a report out. Running it again changes nothing.
 */
class AnchorsConverter {

  /**
   * Converts 1 body.
   *
   * @param string $html
   *   The stored body.
   * @param string $langcode
   *   The body's language, for the heading slugs.
   *
   * @return array
   *   - html: the new body. Stored h2s get no ids: the filter adds them.
   *   - map: old id => heading anchor, for each wrapper id whose heading
   *     anchor differs. Apply it to link fields with mapUri().
   *   - toc: TRUE when a hand-built list was removed.
   *   - ids: the wrapper ids kept in the body. Links from outside the site
   *     could use them, so row L must not drop them without a look.
   *   - missing: in-page links whose target isn't on the page.
   *   - targets: every id a link can land on, with the heading ids.
   */
  public static function convert(string $html, string $langcode = 'en'): array {
    $report = ['html' => $html, 'map' => [], 'toc' => FALSE, 'ids' => [], 'missing' => [], 'targets' => []];
    if (!str_contains($html, 'id=') && !str_contains($html, 'href="#') && stripos($html, '<h2') === FALSE) {
      return $report;
    }
    $dom = Html::load($html);
    $xpath = new \DOMXPath($dom);
    $changed = FALSE;

    foreach ($xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " picc-with-toc ")]') as $layout) {
      foreach ($xpath->query('.//nav[contains(concat(" ", normalize-space(@class), " "), " picc-toc ")]', $layout) as $nav) {
        $nav->parentNode->removeChild($nav);
      }
      foreach ($xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " picc-toc-content ")]', $layout) as $content) {
        static::unwrap($content);
      }
      static::unwrap($layout);
      $report['toc'] = $changed = TRUE;
    }

    // The anchors the filter gives, read from a copy with the ids added.
    $with_ids = new \DOMXPath(Html::load(HeadingAnchors::process(Html::serialize($dom), $langcode)['html']));
    $targets = [];
    foreach ($with_ids->query('//*[@id]') as $element) {
      $targets[$element->getAttribute('id')] = TRUE;
    }
    $report['targets'] = array_keys($targets);
    foreach ($with_ids->query('//*[@id][not(self::h2)]') as $wrapper) {
      $id = $wrapper->getAttribute('id');
      $report['ids'][] = $id;
      $h2 = $with_ids->query('.//h2', $wrapper)->item(0);
      if (!$h2) {
        continue;
      }
      $anchor = $h2->getAttribute('id') ?: HeadingAnchors::slug($h2->textContent, $langcode);
      if ($anchor !== $id) {
        $report['map'][$id] = $anchor;
      }
    }

    foreach ($xpath->query('//a[starts-with(@href, "#")]') as $link) {
      $fragment = substr($link->getAttribute('href'), 1);
      if ($fragment === '') {
        continue;
      }
      if (isset($report['map'][$fragment])) {
        $link->setAttribute('href', '#' . $report['map'][$fragment]);
        $changed = TRUE;
      }
      elseif (!isset($targets[$fragment])) {
        $report['missing'][] = '#' . $fragment;
      }
    }

    if ($changed) {
      $report['html'] = Html::serialize($dom);
    }
    return $report;
  }

  /**
   * Maps a link field URI like "internal:#camps" with a convert() map.
   *
   * Returns the URI unchanged when it has no fragment, or one the map
   * doesn't name.
   */
  public static function mapUri(string $uri, array $map): string {
    if (preg_match('/^(internal:)?#(.+)$/', $uri, $match) && isset($map[$match[2]])) {
      return $match[1] . '#' . $map[$match[2]];
    }
    return $uri;
  }

  /**
   * Replaces an element with its children.
   */
  protected static function unwrap(\DOMElement $element): void {
    $parent = $element->parentNode;
    while ($element->firstChild) {
      $parent->insertBefore($element->firstChild, $element);
    }
    $parent->removeChild($element);
  }

}
