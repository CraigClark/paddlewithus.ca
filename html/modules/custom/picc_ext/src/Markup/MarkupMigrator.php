<?php

namespace Drupal\picc_ext\Markup;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Runs the H15 markup converters over stored body text.
 *
 * 1 pattern per run (drush picc-ext:migrate-markup --pattern=X). It checks
 * every translation of every node and content block with a body. Without
 * $apply it only reports. With it, each changed translation gets a new
 * revision with a log message naming the pattern. The converters are
 * idempotent, so a second run reports nothing to change.
 *
 * Trashed content isn't loaded, so it's never changed.
 */
class MarkupMigrator {

  /**
   * The patterns this migrator knows.
   */
  const PATTERNS = ['anchors'];

  /**
   * The link fields whose "#heading" URIs follow the anchors map.
   */
  const LINK_FIELDS = ['field_banner_primary', 'field_banner_secondary'];

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly EntityFieldManagerInterface $entityFieldManager,
  ) {}

  /**
   * Reports, and with $apply saves, 1 pattern.
   *
   * @return string[]
   *   Report lines.
   */
  public function run(string $pattern, bool $apply = FALSE): array {
    if (!in_array($pattern, static::PATTERNS, TRUE)) {
      return ['Unknown pattern "' . $pattern . '". Use one of: ' . implode(', ', static::PATTERNS) . '.'];
    }
    $lines = [];
    $count = 0;
    foreach (['node', 'block_content'] as $entity_type_id) {
      if (!$this->entityTypeManager->hasDefinition($entity_type_id) || !isset($this->entityFieldManager->getFieldStorageDefinitions($entity_type_id)['body'])) {
        continue;
      }
      $storage = $this->entityTypeManager->getStorage($entity_type_id);
      $ids = $storage->getQuery()->accessCheck(FALSE)->exists('body')->sort($storage->getEntityType()->getKey('id'))->execute();
      foreach ($storage->loadMultiple($ids) as $entity) {
        foreach (array_keys($entity->getTranslationLanguages()) as $langcode) {
          $translation = $entity->getTranslation($langcode);
          $result = $this->anchors($translation);
          if (!$result['changes'] && !$result['notes']) {
            continue;
          }
          $label = $entity_type_id . ' ' . $entity->id() . ' ' . $langcode . ' (' . $translation->label() . ')';
          foreach (array_merge($result['changes'], $result['notes']) as $line) {
            $lines[] = $label . ': ' . $line;
          }
          if ($result['changes']) {
            $count++;
            if ($apply) {
              $this->save($translation, $result, $pattern);
            }
          }
        }
      }
    }
    $lines[] = $count
      ? ($apply ? "Saved $count translations." : "$count translations to change. Nothing saved: run again with --apply.")
      : 'Nothing to change.';
    return $lines;
  }

  /**
   * Plans the anchors pattern for 1 translation.
   *
   * @return array
   *   changes and notes (report lines), and what save() needs.
   */
  protected function anchors(ContentEntityInterface $translation): array {
    $langcode = $translation->language()->getId();
    $body = $translation->get('body');
    $converted = AnchorsConverter::convert((string) $body->value, $langcode);
    $plan = ['changes' => [], 'notes' => [], 'body' => NULL, 'toc' => FALSE, 'links' => []];

    if ($converted['html'] !== (string) $body->value) {
      $plan['body'] = $converted['html'];
      foreach ($converted['map'] as $old => $new) {
        $plan['changes'][] = "body links #$old become #$new";
      }
      if ($converted['toc']) {
        $plan['changes'][] = 'the hand-built "On this page" list is removed';
      }
    }
    if ($converted['toc'] && $translation->hasField('field_show_toc') && empty($translation->get('field_show_toc')->value)) {
      $plan['toc'] = TRUE;
      $plan['changes'][] = "\"Show 'On this page' list\" is turned on";
    }
    foreach (static::LINK_FIELDS as $field_name) {
      if (!$translation->hasField($field_name) || $translation->get($field_name)->isEmpty()) {
        continue;
      }
      $uri = (string) $translation->get($field_name)->uri;
      $new = AnchorsConverter::mapUri($uri, $converted['map']);
      if ($new !== $uri) {
        $plan['links'][$field_name] = $new;
        $plan['changes'][] = "$field_name $uri becomes $new";
      }
      elseif (preg_match('/^(?:internal:)?#(.+)$/', $uri, $match) && !in_array($match[1], $converted['targets'], TRUE)) {
        $plan['notes'][] = "$field_name $uri has no target on this page";
      }
    }
    foreach ($converted['missing'] as $fragment) {
      $plan['notes'][] = "body link $fragment has no target on this page";
    }
    if ($converted['ids']) {
      $plan['notes'][] = 'ids kept for links from outside the site: ' . implode(', ', $converted['ids']);
    }
    return $plan;
  }

  /**
   * Saves a translation's plan as a new revision.
   */
  protected function save(ContentEntityInterface $translation, array $plan, string $pattern): void {
    if ($plan['body'] !== NULL) {
      $translation->get('body')->value = $plan['body'];
    }
    if ($plan['toc']) {
      $translation->set('field_show_toc', TRUE);
    }
    foreach ($plan['links'] as $field_name => $uri) {
      $translation->get($field_name)->uri = $uri;
    }
    if ($translation->getEntityType()->isRevisionable()) {
      $translation->setNewRevision(TRUE);
      if (method_exists($translation, 'setRevisionLogMessage')) {
        $translation->setRevisionLogMessage("Markup migration: $pattern (refresh H15)");
      }
    }
    $translation->save();
  }

}
