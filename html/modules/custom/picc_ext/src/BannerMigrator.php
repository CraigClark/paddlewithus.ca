<?php

namespace Drupal\picc_ext;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Moves hand-built body heroes into the banner page title fields.
 *
 * One-off content move for refresh H13. It finds every page whose body has
 * a hero (or takes a list of node IDs). For each node and translation, it
 * reads the first section.picc-hero in the body:
 * - The photo (drupal-media) becomes the primary image, only when the node
 *   has none. An existing primary image wins (it's also the share image).
 * - p.picc-lead becomes the banner text.
 * - Each a.btn becomes a button: the first primary, the second secondary.
 * - The section is removed from the body, and "Show a banner at the top of the page" is
 *   turned on.
 * The H1 is compared with the title and reported, never changed.
 */
class BannerMigrator {


  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly EntityRepositoryInterface $entityRepository,
  ) {}

  /**
   * Plans, and with $apply saves, the move for the given nodes.
   *
   * @param int[]|null $nids
   *   Node IDs, or NULL for every page whose body has a hero (node IDs
   *   differ between local and prod, so don't rely on a fixed list).
   * @param bool $apply
   *   FALSE (the default) only reports. TRUE saves a new revision per node.
   * @param bool $force
   *   Move a hero even when it holds content no field takes (it's lost).
   *
   * @return string[]
   *   Report lines.
   */
  public function run(?array $nids = NULL, bool $apply = FALSE, bool $force = FALSE): array {
    $lines = [];
    $storage = $this->entityTypeManager->getStorage('node');
    $nids ??= $this->findHeroNodes();
    if (!$nids) {
      $lines[] = 'No page has a hero section in its body. Nothing to move.';
    }
    foreach ($nids as $nid) {
      $node = $storage->load($nid);
      if (!$node instanceof NodeInterface || !$node->hasField('field_banner') || !$node->hasField('body')) {
        $lines[] = "$nid: skipped, not a page with banner fields.";
        continue;
      }
      $changed = FALSE;
      $plans = [];
      $refused = FALSE;
      foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
        $translation = $node->getTranslation($langcode);
        $plans[$langcode] = $plan = $this->plan($translation);
        $lines = array_merge($lines, $this->describe($nid, $langcode, $translation, $plan));
        if ($plan['unexpected']) {
          $lines[] = "$nid $langcode: " . ($force ? 'moving anyway (--force), this is lost' : 'not moved') . ': unexpected content in hero: ' . implode(', ', $plan['unexpected']);
          $refused = $refused || !$force;
        }
      }
      if ($refused) {
        $lines[] = "$nid: skipped. Fix the hero by hand, or run with --force to drop what's listed.";
        continue;
      }
      foreach ($plans as $langcode => $plan) {
        $translation = $node->getTranslation($langcode);
        // A dry run never touches the entity, not even in memory.
        if (!$apply || $plan['hero'] === NULL) {
          // Translations without a hero share the box and image, which the
          // default translation sets.
          continue;
        }
        $this->apply($translation, $plan);
        $changed = TRUE;
      }
      if ($apply && $changed) {
        $node->setNewRevision(TRUE);
        $node->setRevisionLogMessage('Moved the hero section into the banner page title fields (refresh H13).');
        $node->setRevisionCreationTime(\Drupal::time()->getRequestTime());
        $node->save();
        $lines[] = "$nid: saved.";
      }
    }
    if (!$apply) {
      $lines[] = 'Dry run: nothing saved. Run again with --apply to save.';
    }
    return $lines;
  }

  /**
   * Finds the pages whose body, in any language, mentions picc-hero.
   *
   * plan() then confirms there's a real section.picc-hero.
   *
   * @return int[]
   *   Node IDs, lowest first.
   */
  public function findHeroNodes(): array {
    $nids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->condition('type', 'page')
      ->condition('body.value', 'picc-hero', 'CONTAINS')
      ->accessCheck(FALSE)
      ->execute();
    $nids = array_map('intval', array_values($nids));
    sort($nids);
    return $nids;
  }

  /**
   * Reads the hero from one translation's body.
   *
   * @return array
   *   Keys: hero (bool|null), image (media ID|null), text, buttons
   *   (list of [uri, title]), h1, body (the body without the hero).
   */
  public function plan(NodeInterface $translation): array {
    $plan = ['hero' => NULL, 'image' => NULL, 'text' => '', 'buttons' => [], 'h1' => '', 'body' => NULL, 'unexpected' => []];
    $read = $this->readHero((string) $translation->get('body')->value);
    if ($read === NULL) {
      return $plan;
    }
    unset($read['eyebrow']);
    return ['hero' => TRUE] + $read + $plan;
  }

  /**
   * Reads the first section.picc-hero in some HTML.
   *
   * @param string $html
   *   A body value.
   * @param bool $eyebrow
   *   Map a p.picc-eyebrow (the Banner block has a field for it). Pages
   *   don't, so for them it's unexpected content.
   *
   * @return array|null
   *   NULL when there's no hero section. Otherwise keys: image (media
   *   ID|null), eyebrow, h1, text, buttons (list of [uri, title]),
   *   unexpected (string[]), body (the HTML without the hero).
   */
  public function readHero(string $html, bool $eyebrow = FALSE): ?array {
    if (!str_contains($html, 'picc-hero')) {
      return NULL;
    }
    $dom = Html::load($html);
    $xpath = new \DOMXPath($dom);
    $hero = $xpath->query("//section[contains(concat(' ', normalize-space(@class), ' '), ' picc-hero ')]")->item(0);
    if (!$hero) {
      return NULL;
    }
    $read = ['image' => NULL, 'eyebrow' => '', 'h1' => '', 'text' => '', 'buttons' => []];
    $media = $xpath->query('.//drupal-media[@data-entity-uuid]', $hero)->item(0);
    if ($media) {
      $found = $this->entityRepository->loadEntityByUuid('media', $media->getAttribute('data-entity-uuid'));
      $read['image'] = $found ? (int) $found->id() : NULL;
    }
    $text = fn (?\DOMNode $node): string => $node ? trim(preg_replace('/\s+/', ' ', $node->textContent)) : '';
    $read['h1'] = $text($xpath->query('.//h1', $hero)->item(0));
    $read['text'] = $text($xpath->query(".//p[contains(concat(' ', normalize-space(@class), ' '), ' picc-lead ')]", $hero)->item(0));
    if ($eyebrow) {
      $read['eyebrow'] = $text($xpath->query(".//p[contains(concat(' ', normalize-space(@class), ' '), ' picc-eyebrow ')]", $hero)->item(0));
    }
    foreach ($xpath->query(".//a[contains(concat(' ', normalize-space(@class), ' '), ' btn ')]", $hero) as $link) {
      $read['buttons'][] = [$this->linkUri($link), $text($link)];
    }
    $read['unexpected'] = $this->unexpected($hero, $eyebrow);
    $hero->parentNode->removeChild($hero);
    $read['body'] = ltrim(Html::serialize($dom));
    return $read;
  }

  /**
   * Turns a hero link into a link field URI.
   *
   * A link to a site entity (Linkit adds data-entity-type and
   * data-entity-uuid) is found by its UUID, since node IDs differ between
   * local and prod. Otherwise the href is used.
   */
  protected function linkUri(\DOMElement $link): string {
    $type = $link->getAttribute('data-entity-type');
    $uuid = $link->getAttribute('data-entity-uuid');
    if ($type !== '' && $uuid !== '') {
      $entity = $this->entityRepository->loadEntityByUuid($type, $uuid);
      if ($entity) {
        return 'entity:' . $type . '/' . $entity->id();
      }
    }
    return $this->uri($link->getAttribute('href'));
  }

  /**
   * Lists what's in a hero that the move doesn't map to a field.
   *
   * Mapped: 1 drupal-media, div.picc-hero__body, 1 h1, 1 p.picc-lead,
   * p.picc-actions with its a.btn links and any br between them (dropped,
   * the buttons sit side by side), and the plain text inside the h1, the
   * lead and the links. With $eyebrow, 1 p.picc-eyebrow too. Anything else
   * (another paragraph, a second image, markup inside the lead) would be
   * lost when the section goes.
   *
   * @return string[]
   *   Short descriptions, empty when everything maps.
   */
  protected function unexpected(\DOMElement $hero, bool $eyebrow = FALSE): array {
    $found = [];
    $counts = [];
    $walk = function (\DOMNode $parent, ?string $parent_key = NULL) use (&$walk, &$found, &$counts, $eyebrow): void {
      foreach ($parent->childNodes as $child) {
        if ($child instanceof \DOMText) {
          if (trim($child->textContent) !== '') {
            $found[] = 'text "' . mb_strimwidth(trim($child->textContent), 0, 40, '…') . '"';
          }
          continue;
        }
        if (!$child instanceof \DOMElement) {
          continue;
        }
        $classes = ' ' . preg_replace('/\s+/', ' ', $child->getAttribute('class')) . ' ';
        $tag = strtolower($child->tagName);
        $key = match (TRUE) {
          $tag === 'drupal-media' => 'media',
          $tag === 'div' && str_contains($classes, ' picc-hero__body ') => 'body',
          $tag === 'h1' => 'h1',
          $tag === 'p' && str_contains($classes, ' picc-lead ') => 'lead',
          $tag === 'p' && str_contains($classes, ' picc-actions ') => 'actions',
          $tag === 'p' && $eyebrow && str_contains($classes, ' picc-eyebrow ') => 'eyebrow',
          $tag === 'a' && str_contains($classes, ' btn ') => 'button',
          $tag === 'br' && $parent_key === 'actions' => 'br',
          default => NULL,
        };
        $counts[$key] = ($counts[$key] ?? 0) + 1;
        if ($key === 'br') {
          continue;
        }
        if ($key === NULL || ($key !== 'button' && $counts[$key] > 1)) {
          $found[] = '<' . $tag . ($child->getAttribute('class') ? ' class="' . $child->getAttribute('class') . '"' : '') . '>';
          continue;
        }
        if (in_array($key, ['h1', 'lead', 'eyebrow', 'button'], TRUE)) {
          // Only plain text inside: any element in here would be lost.
          foreach ($child->childNodes as $inner) {
            if ($inner instanceof \DOMElement) {
              $found[] = '<' . strtolower($inner->tagName) . '> inside ' . $key;
            }
          }
          continue;
        }
        $walk($child, $key);
      }
    };
    $walk($hero);
    if (($counts['button'] ?? 0) > 2) {
      $found[] = ($counts['button'] - 2) . ' extra button(s)';
    }
    return $found;
  }

  /**
   * Turns a link's href into a link field URI.
   */
  public function uri(string $href): string {
    $href = trim($href);
    if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, '/')) {
      return 'internal:' . ($href === '' ? '/' : $href);
    }
    return $href;
  }

  /**
   * Puts the plan into the translation's fields.
   */
  protected function apply(NodeInterface $translation, array $plan): void {
    // Shared fields: set them once, from the default translation.
    if ($translation->isDefaultTranslation()) {
      $translation->set('field_banner', 1);
      if ($translation->get('field_page_primary_image')->isEmpty() && $plan['image']) {
        $translation->set('field_page_primary_image', $plan['image']);
      }
    }
    if ($plan['hero'] === NULL) {
      return;
    }
    $translation->set('field_banner_text', $plan['text']);
    $fields = ['field_banner_primary', 'field_banner_secondary'];
    foreach ($fields as $i => $field) {
      $button = $plan['buttons'][$i] ?? NULL;
      $translation->set($field, $button ? ['uri' => $button[0], 'title' => $button[1]] : []);
    }
    $body = $translation->get('body')->first()->getValue();
    $body['value'] = $plan['body'];
    $translation->set('body', $body);
  }

  /**
   * Report lines for one translation.
   */
  protected function describe(int $nid, string $langcode, NodeInterface $translation, array $plan): array {
    $prefix = "$nid $langcode";
    if ($plan['hero'] === NULL) {
      return $translation->isDefaultTranslation()
        ? ["$prefix: no hero section in the body, nothing to move."]
        : ["$prefix: no hero section. Gets the shared banner box and image. The banner text falls back to this translation's summary."];
    }
    $current = $translation->get('field_page_primary_image')->target_id;
    $image = $current ? "keeps primary image $current" . ($plan['image'] && (int) $current !== $plan['image'] ? " (drops hero photo {$plan['image']})" : '') : ($plan['image'] ? "primary image from the hero photo {$plan['image']}" : 'NO IMAGE FOUND');
    $lines = ["$prefix: $image."];
    $lines[] = "$prefix: banner text: " . ($plan['text'] !== '' ? $plan['text'] : '(none, the summary shows)');
    foreach ($plan['buttons'] as $i => [$uri, $title]) {
      $lines[] = "$prefix: " . ($i === 0 ? 'primary' : ($i === 1 ? 'secondary' : 'EXTRA, NOT MOVED')) . " button: $title -> $uri";
    }
    $lines[] = "$prefix: " . ($plan['h1'] === $translation->label() ? 'H1 matches the title.' : "H1 \"{$plan['h1']}\" DIFFERS from the title \"{$translation->label()}\". Title left as is.");
    $lines[] = "$prefix: hero section removed from the body (" . strlen((string) $translation->get('body')->value) . ' to ' . strlen($plan['body']) . ' characters).';
    return $lines;
  }

}
