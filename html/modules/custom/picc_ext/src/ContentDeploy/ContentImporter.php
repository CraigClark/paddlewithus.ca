<?php

namespace Drupal\picc_ext\ContentDeploy;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\State\StateInterface;

/**
 * Brings an export from ContentExporter into this site.
 *
 * Refresh H16. Run once on each target: drush picc-ext:content-import. It
 * plans everything first and refuses before writing anything when:
 * - the export names an entity type outside ALLOWED,
 * - a product is missing (products are made by scripts, never here),
 * - an entity is in this site's Trash,
 * - a referenced UUID is neither in the export nor on this site,
 * - an entity changed here since the local copy (conflict).
 * Then, only with $apply and the site in maintenance mode, it saves it all
 * in 1 database transaction. It never saves, deletes or changes anything
 * outside ALLOWED: orders, order items, variations, stock, profiles and
 * users are never written.
 *
 * Conflict check: each revisionable entity's current revision here must be
 * one of the export's [revision id, revision time] pairs, the history it had
 * locally. Ids run on from the same point on both sides, so a revision made
 * only here has an id the export may know, but not its time. Products have
 * no revisions: the report lists every field that differs, for a person to
 * read before --apply.
 *
 * Values are compared first, so a second run says "Nothing to change".
 */
class ContentImporter {

  /**
   * The entity types this import may write.
   */
  const ALLOWED = ['node', 'block_content', 'commerce_product'];

  /**
   * Types it may also look up as reference targets, never write.
   */
  const LOOKUP = ['media', 'file', 'taxonomy_term'];

  /**
   * The revision log on every save.
   */
  const LOG = 'Refresh content deploy';

  /**
   * Ids of entities saved in this run, by "type:uuid".
   */
  protected array $ids = [];

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly FieldCodec $codec,
    protected readonly Connection $database,
    protected readonly StateInterface $state,
    protected readonly TimeInterface $time,
    protected readonly AccountSwitcherInterface $accountSwitcher,
    protected readonly ?object $trashManager = NULL,
  ) {}

  /**
   * Plans, and with $apply saves, an export.
   *
   * @param array $export
   *   The decoded content.json.
   * @param bool $apply
   *   FALSE (the default) only reports.
   * @param string|null $owner
   *   The user name that owns new entities. Only resolved to a uid: it's
   *   never written to the report or the revision log.
   *
   * @return string[]
   *   Report lines.
   */
  public function run(array $export, bool $apply = FALSE, ?string $owner = NULL): array {
    $this->ids = [];
    $uid = $this->ownerId($owner);
    $plan = $this->plan($export, $uid);
    $lines = $plan['lines'];
    if ($uid === NULL) {
      // Say it first, so nobody reads a clean dry run as validated.
      array_unshift($lines, 'No --owner: validation skipped.');
    }
    // Before any refusal, so a typo shows on every dry run.
    if ($owner !== NULL && $owner !== '') {
      $lines[] = $uid === NULL ? 'The --owner account isn\'t on this site.' : 'The --owner account is uid ' . $uid . '.';
    }
    if ($plan['refusals']) {
      return array_merge($lines, array_map(fn($line) => 'REFUSED: ' . $line, $plan['refusals']), ['Nothing saved.']);
    }
    $changes = array_filter($plan['records'], fn($item) => $item['action'] !== 'unchanged');
    if (!$changes) {
      return array_merge($lines, ['Nothing to change.']);
    }
    if (!$apply) {
      return array_merge($lines, [count($changes) . ' entities to create or update. Nothing saved: run again with --apply.']);
    }
    if (!$this->state->get('system.maintenance_mode')) {
      return array_merge($lines, ['REFUSED: put the site in maintenance mode and take a database snapshot first.', 'Nothing saved.']);
    }
    if ($uid === NULL) {
      return array_merge($lines, ['REFUSED: --owner must name an existing account.', 'Nothing saved.']);
    }

    $transaction = $this->database->startTransaction();
    try {
      $deferred = [];
      foreach ($changes as $item) {
        $deferred[] = [$item, $this->save($item, $uid)];
      }
      // Links and references to entities this run created.
      foreach ($deferred as [$item, $pending]) {
        if ($pending) {
          $this->saveDeferred($item, $pending);
        }
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      return array_merge($lines, ['FAILED, rolled back: ' . $e->getMessage(), 'Nothing saved.']);
    }
    $transaction->commitOrRelease();
    $lines[] = 'Saved ' . count($changes) . ' entities.';
    return $lines;
  }

  /**
   * Works out what each record needs, and every reason to stop.
   */
  protected function plan(array $export, ?int $uid): array {
    $plan = ['records' => [], 'lines' => [], 'refusals' => []];
    $in_export = [];
    foreach ($export['entities'] ?? [] as $record) {
      $in_export[$record['type'] . ':' . $record['uuid']] = TRUE;
    }

    foreach ($export['entities'] ?? [] as $record) {
      $type = $record['type'];
      $name = "$type {$record['uuid']} (" . ($record['translations'][$record['langcode']]['label'] ?? '') . ')';
      if (!in_array($type, static::ALLOWED, TRUE)) {
        $plan['refusals'][] = "$name: this import never writes $type.";
        continue;
      }
      $target = $this->find($type, $record['uuid']);
      if ($target === FALSE) {
        $plan['refusals'][] = "$name is in this site's Trash. Restore or purge it by hand first.";
        continue;
      }
      if (!$target && $type === 'commerce_product') {
        $plan['refusals'][] = "$name isn't on this site. Run the product scripts first.";
        continue;
      }
      if (!$target) {
        if ($uid !== NULL) {
          array_push($plan['refusals'], ...$this->violations($record, NULL, $uid, $name));
        }
        $plan['records'][] = ['action' => 'create', 'record' => $record, 'target' => NULL];
        $plan['lines'][] = "$name: create, in " . implode(', ', array_keys($record['translations'])) . '.';
        continue;
      }
      try {
        $diffs = $this->diff($record, $target);
      }
      catch (\RuntimeException $e) {
        $plan['refusals'][] = "$name: " . $e->getMessage() . ' Fix it on this site first.';
        continue;
      }
      if (!$diffs) {
        $plan['records'][] = ['action' => 'unchanged', 'record' => $record, 'target' => $target];
        continue;
      }
      if ($conflict = $this->conflict($record, $target)) {
        $plan['refusals'][] = "$name: $conflict Fields that differ: " . implode(', ', array_keys($diffs)) . '. Reconcile by hand, export again, and rerun.';
        continue;
      }
      if ($uid !== NULL) {
        array_push($plan['refusals'], ...$this->violations($record, $target, $uid, $name));
      }
      $plan['records'][] = ['action' => 'update', 'record' => $record, 'target' => $target];
      foreach ($diffs as $field => $diff) {
        $plan['lines'][] = "$name: update $field" . ($type === 'commerce_product' ? ": $diff" : '.');
      }
    }

    // Every reference must be in the export or on this site.
    foreach ($export['required'] ?? [] as [$type, $uuid]) {
      if (isset($in_export["$type:$uuid"])) {
        continue;
      }
      if (!in_array($type, array_merge(static::ALLOWED, static::LOOKUP), TRUE)) {
        $plan['refusals'][] = "The content refers to $type $uuid, a type this import can't check.";
      }
      elseif (!$this->find($type, $uuid)) {
        $plan['refusals'][] = "The content refers to $type $uuid, which is neither in the export nor on this site.";
      }
    }
    return $plan;
  }

  /**
   * Lists what differs, as "langcode field" => a short old-to-new note.
   */
  protected function diff(array $record, ContentEntityInterface $target): array {
    $diffs = [];
    $keys = $target->getEntityType()->getKeys();
    foreach ($record['translations'] as $langcode => $values) {
      if (!$target->hasTranslation($langcode)) {
        $diffs["$langcode (new translation)"] = 'added';
        continue;
      }
      $translation = $target->getTranslation($langcode);
      $compare = ['label' => [(string) $translation->label(), $values['label']]];
      if (array_key_exists('status', $values) && !empty($keys['published'])) {
        $compare['status'] = [(bool) $translation->get($keys['published'])->value, $values['status']];
      }
      foreach ($values['fields'] as $field_name => $encoded) {
        $compare[$field_name] = [$this->withoutEntityHrefs($this->codec->encode($translation->get($field_name))), $this->withoutEntityHrefs($encoded)];
      }
      foreach ($compare as $field_name => [$old, $new]) {
        if ($old !== $new) {
          $diffs["$langcode $field_name"] = $this->short($old) . ' -> ' . $this->short($new);
        }
      }
    }
    return $diffs;
  }

  /**
   * Returns why a target can't be updated, or NULL.
   */
  protected function conflict(array $record, ContentEntityInterface $target): ?string {
    if ($record['created_by_script'] || $record['history'] === NULL || !$target->getEntityType()->isRevisionable()) {
      return NULL;
    }
    $created = $target->getEntityType()->getRevisionMetadataKey('revision_created');
    $current = [(int) $target->getRevisionId(), $created && $target->hasField($created) ? (int) $target->get($created)->value : NULL];
    if (in_array($current, $record['history'], TRUE)) {
      return NULL;
    }
    $last = end($record['history']);
    return sprintf('changed on this site since the local copy (revision %d of %s here, last local revision %d).', $current[0], $current[1] ? date('Y-m-d H:i', $current[1]) : '?', $last[0] ?? 0);
  }

  /**
   * Saves 1 record. Returns the fields it couldn't set yet.
   */
  protected function save(array $item, int $uid): array {
    $record = $item['record'];
    [$entity, $pending] = $this->build($record, $item['target'], $uid);
    if ($entity->getEntityType()->isRevisionable()) {
      $entity->setNewRevision(TRUE);
      if ($entity instanceof RevisionLogInterface) {
        $entity->setRevisionLogMessage(static::LOG);
        $entity->setRevisionUserId($uid);
        $entity->setRevisionCreationTime($this->time->getRequestTime());
      }
    }
    $entity->save();
    $this->ids["{$record['type']}:{$record['uuid']}"] = $entity->id();
    return $pending;
  }

  /**
   * Returns the record's entity with its values set, not saved, and the
   * fields that wait for the 2nd pass.
   */
  protected function build(array $record, ?ContentEntityInterface $entity, int $uid): array {
    $storage = $this->storage($record['type']);
    $keys = $storage->getEntityType()->getKeys();
    if (!$entity) {
      $entity = $storage->create([
        $keys['bundle'] => $record['bundle'],
        'uuid' => $record['uuid'],
        $keys['langcode'] => $record['langcode'],
        $keys['label'] => $record['translations'][$record['langcode']]['label'],
      ] + (isset($keys['owner']) ? [$keys['owner'] => $uid] : []));
    }
    $pending = [];
    foreach ($record['translations'] as $langcode => $values) {
      $translation = $entity->hasTranslation($langcode) ? $entity->getTranslation($langcode) : $entity->addTranslation($langcode, [$keys['label'] => $values['label']] + (isset($keys['owner']) ? [$keys['owner'] => $uid] : []));
      $translation->set($keys['label'], $values['label']);
      if (array_key_exists('status', $values) && !empty($keys['published'])) {
        $translation->set($keys['published'], $values['status']);
      }
      foreach ($values['fields'] as $field_name => $encoded) {
        try {
          $translation->set($field_name, $this->codec->decode($encoded, $this->resolver(FALSE)));
        }
        catch (\RuntimeException) {
          // A target this run creates later: set it in the 2nd pass.
          $pending[$langcode][$field_name] = $encoded;
        }
      }
    }
    return [$entity, $pending];
  }

  /**
   * Validates a record as the owner would save it, and lists each problem.
   *
   * Runs as the --owner account, so text format access is checked as a
   * real editor's. Only the fields the import sets are checked. Fields that
   * point at entities this run creates are checked when they're saved.
   */
  protected function violations(array $record, ?ContentEntityInterface $target, int $uid, string $name): array {
    [$entity, $pending] = $this->build($record, $target ? clone $target : NULL, $uid);
    $keys = $entity->getEntityType()->getKeys();
    $problems = [];
    $this->accountSwitcher->switchTo($this->entityTypeManager->getStorage('user')->load($uid));
    try {
      foreach ($record['translations'] as $langcode => $values) {
        $checked = array_diff(array_merge(array_keys($values['fields']), [$keys['label'], $keys['published'] ?? '']), array_keys($pending[$langcode] ?? []));
        foreach ($entity->getTranslation($langcode)->validate() as $violation) {
          $field = strtok($violation->getPropertyPath(), '.');
          if (in_array($field, $checked, TRUE)) {
            $problems[] = "$name: $langcode $field: " . strip_tags((string) $violation->getMessage());
          }
        }
      }
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
    return $problems;
  }

  /**
   * Drops the stored href of links that carry an entity UUID.
   *
   * The entity_links filter (core) rebuilds those hrefs from the UUID when
   * the text is shown, so a local node id in the stored href isn't a
   * difference.
   */
  protected function withoutEntityHrefs(array $items): array {
    foreach ($items as &$item) {
      foreach (['value', 'summary'] as $property) {
        if (isset($item[$property]) && is_string($item[$property]) && str_contains($item[$property], 'data-entity-uuid')) {
          $item[$property] = preg_replace_callback('/<a\b[^>]*\bdata-entity-uuid="[^"]*"[^>]*>/', fn($m) => preg_replace('/\shref="[^"]*"/', '', $m[0]), $item[$property]);
        }
      }
    }
    return $items;
  }

  /**
   * Sets the fields the 1st pass couldn't, in the same revision.
   */
  protected function saveDeferred(array $item, array $pending): void {
    $record = $item['record'];
    $entity = $this->storage($record['type'])->load($this->ids["{$record['type']}:{$record['uuid']}"]);
    foreach ($pending as $langcode => $fields) {
      foreach ($fields as $field_name => $encoded) {
        $entity->getTranslation($langcode)->set($field_name, $this->codec->decode($encoded, $this->resolver(TRUE)));
      }
    }
    if ($entity->getEntityType()->isRevisionable()) {
      $entity->setNewRevision(FALSE);
    }
    $entity->save();
  }

  /**
   * Returns the UUID-to-id resolver for FieldCodec::decode().
   */
  protected function resolver(bool $final): callable {
    return function (string $type, string $uuid) use ($final) {
      if (isset($this->ids["$type:$uuid"])) {
        return $this->ids["$type:$uuid"];
      }
      $entity = in_array($type, array_merge(static::ALLOWED, static::LOOKUP), TRUE) ? $this->find($type, $uuid) : NULL;
      return $entity ? $entity->id() : NULL;
    };
  }

  /**
   * Finds an entity by UUID: the entity, NULL, or FALSE when it's trashed.
   */
  protected function find(string $type, string $uuid): ContentEntityInterface|null|false {
    $storage = $this->storage($type);
    $found = $storage->loadByProperties(['uuid' => $uuid]);
    if ($found) {
      return reset($found);
    }
    if ($this->trashManager && $this->trashManager->isEntityTypeEnabled($type)) {
      // A query, not a load: loading a trashed entity returns nothing here.
      $trashed = $this->trashManager->executeInTrashContext('inactive', fn() => $storage->getQuery()->accessCheck(FALSE)->condition('uuid', $uuid)->execute());
      if ($trashed) {
        return FALSE;
      }
    }
    return NULL;
  }

  /**
   * Returns a storage this import may use.
   *
   * @throws \LogicException
   *   For any other entity type.
   */
  protected function storage(string $type) {
    if (!in_array($type, array_merge(static::ALLOWED, static::LOOKUP), TRUE)) {
      throw new \LogicException("The content import never touches $type.");
    }
    return $this->entityTypeManager->getStorage($type);
  }

  /**
   * Resolves the owner's name to a uid, the only user lookup.
   */
  protected function ownerId(?string $name): ?int {
    if ($name === NULL || $name === '') {
      return NULL;
    }
    $found = $this->entityTypeManager->getStorage('user')->loadByProperties(['name' => $name]);
    $user = reset($found);
    return $user ? (int) $user->id() : NULL;
  }

  /**
   * Shortens a value for the report.
   */
  protected function short(mixed $value): string {
    $text = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return '"' . Unicode::truncate(preg_replace('/\s+/', ' ', (string) $text), 60, FALSE, TRUE) . '"';
  }

}
