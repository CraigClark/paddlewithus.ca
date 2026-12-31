<?php

namespace Drupal\picc_ext\ContentDeploy;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Menu\MenuLinkManagerInterface;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\State\StateInterface;
use Drupal\pathauto\PathautoState;
use Drupal\redirect\Entity\Redirect;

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
 *
 * Files and crops (set 2): a file is unchanged when this site has its UUID
 * at the same uri with the same bytes. A new file's bytes come from the
 * export folder, checked by sha256, and are written to their uri just before
 * the transaction, then checked again. If anything fails before the commit,
 * exactly the files this run wrote are deleted. Bytes already at the uri with
 * the same sha256 (a run that stopped part way) are reused, never deleted.
 * A crop is found by UUID, with the same conflict check as other types. A new
 * crop is refused if its file already has a crop of that type here.
 *
 * Aliases (set 3) are written as path_alias entities, by UUID, never through
 * the path field: the field edits whichever alias is newest here, and on a
 * site with an old alias left over that's the wrong row. Each entity with
 * aliases is saved with pathauto off (so pathauto never makes its own), then
 * its replaced aliases are deleted (a soft delete with Trash), then aliases
 * are updated, then created with the export's UUID. Refused: an alias here
 * that isn't in the export or replaced_aliases, an alias another path uses,
 * and an order where the newest alias here wouldn't be the export's newest.
 * Those writes make the redirect module delete redirects from each new alias
 * and add one from each changed alias's old text. The plan predicts and
 * lists both.
 *
 * Menu links save parents first. Redirects are found by UUID, then by their
 * hash (source and language), and are refused when their source would still
 * be a live alias here.
 */
class ContentImporter {

  /**
   * The entity types this import may write.
   */
  const ALLOWED = ['file', 'crop', 'media', 'node', 'block_content', 'commerce_product', 'menu_link_content', 'redirect'];

  /**
   * Types it writes only as part of another record: aliases.
   */
  const ALSO_WRITES = ['path_alias'];

  /**
   * Types it may also look up as reference targets, never write.
   */
  const LOOKUP = ['taxonomy_term'];

  /**
   * The only file scheme the import writes.
   */
  const SCHEME = 'public://';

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
    protected readonly FileSystemInterface $fileSystem,
    protected readonly KeyValueFactoryInterface $keyValue,
    protected readonly MenuLinkManagerInterface $menuLinks,
    protected readonly ConfigFactoryInterface $configFactory,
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
   * @param string|null $folder
   *   The export folder, which holds the file bytes.
   *
   * @return string[]
   *   Report lines.
   */
  public function run(array $export, bool $apply = FALSE, ?string $owner = NULL, ?string $folder = NULL): array {
    $this->ids = [];
    $uid = $this->ownerId($owner);
    $plan = $this->plan($export, $uid, $folder);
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
    $alias_writes = array_sum(array_map(fn($group) => count($group['ops']), $plan['aliases']));
    if (!$changes && !$alias_writes) {
      return array_merge($lines, ['Nothing to change.']);
    }
    $new_files = array_filter($changes, fn($item) => $item['record']['type'] === 'file');
    if ($new_files) {
      $lines[] = sprintf('%d files to write, %s.', count($new_files), ByteSizeMarkup::create(array_sum(array_map(fn($item) => $item['record']['size'], $new_files))));
    }
    if ($alias_writes) {
      $lines[] = $alias_writes . ' alias writes.';
    }
    if (!$apply) {
      return array_merge($lines, [count(array_filter($changes, fn($item) => $item['action'] !== 'aliases')) . ' entities to create or update. Nothing saved: run again with --apply.']);
    }
    if (!$this->state->get('system.maintenance_mode')) {
      return array_merge($lines, ['REFUSED: put the site in maintenance mode and take a database snapshot first.', 'Nothing saved.']);
    }
    if ($uid === NULL) {
      return array_merge($lines, ['REFUSED: --owner must name an existing account.', 'Nothing saved.']);
    }

    // The bytes first: the file entities and media need them on disk.
    $written = [];
    try {
      foreach ($new_files as $item) {
        if (!$item['reuse']) {
          $this->writeBytes($item, $written);
        }
      }
    }
    catch (\Throwable $e) {
      $this->deleteWritten($written);
      return array_merge($lines, ['FAILED: ' . $e->getMessage(), 'Nothing saved.']);
    }

    $transaction = $this->database->startTransaction();
    try {
      $deferred = [];
      // Replaced aliases of entities the export doesn't carry, before any
      // save: the entities below may take their text. Only rows of entities
      // this run doesn't save.
      $this->writeAliases('', $plan['aliases']['']['ops'] ?? []);
      foreach ($changes as $item) {
        $type = $item['record']['type'];
        $deferred[] = [$item, match (TRUE) {
          $type === 'file' => $this->saveFile($item, $uid),
          $type === 'crop' => $this->saveCrop($item, $uid),
          $type === 'redirect' => $this->saveRedirect($item),
          $item['action'] === 'aliases' => [],
          default => $this->save($item, $uid),
        }];
        $key = "$type:{$item['record']['uuid']}";
        if (isset($plan['aliases'][$key])) {
          $this->writeAliases($key, $plan['aliases'][$key]['ops']);
        }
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
      $this->deleteWritten($written);
      return array_merge($lines, ['FAILED, rolled back: ' . $e->getMessage(), 'Nothing saved.']);
    }
    $transaction->commitOrRelease();
    $lines[] = 'Saved ' . count(array_filter($changes, fn($item) => $item['action'] !== 'aliases')) . ' entities' . ($alias_writes ? " and $alias_writes alias writes" : '') . '.';
    return $lines;
  }

  /**
   * Works out what each record needs, and every reason to stop.
   */
  protected function plan(array $export, ?int $uid, ?string $folder = NULL): array {
    $plan = [
      'records' => [],
      'lines' => [],
      'refusals' => [],
      // Alias writes by "type:uuid" (or '' for replaced aliases of entities
      // the export doesn't carry), and what they do to redirects.
      'aliases' => [],
      // Alias rows whose text this run gives up (deleted or updated), by id.
      'alias_freed' => [],
      'alias_added' => [],
      'auto_redirects' => [],
      'redirect_deletes' => [],
    ];
    $in_export = [];
    $files = [];
    $parents = [];
    foreach ($export['entities'] ?? [] as $record) {
      $in_export[$record['type'] . ':' . $record['uuid']] = TRUE;
      if ($record['type'] === 'file') {
        $files[$record['uuid']] = $record;
      }
      if ($record['type'] === 'menu_link_content' && preg_match('/^menu_link_content:(.+)$/', (string) ($record['translations'][$record['langcode']]['fields']['parent'][0]['value'] ?? ''), $match)) {
        $parents[$record['uuid']] = $match[1];
      }
    }
    $replaced = [];
    foreach ($export['replaced_aliases'] ?? [] as $entry) {
      $replaced[implode(':', $entry['entity'])][] = $entry;
    }
    // Files, then crops, then media, then what uses them. Menu links: parents
    // before children.
    $records = $export['entities'] ?? [];
    $order = array_flip(static::ALLOWED);
    $depth = function (string $uuid) use ($parents): int {
      $depth = 0;
      while (isset($parents[$uuid]) && $depth < 10) {
        $uuid = $parents[$uuid];
        $depth++;
      }
      return $depth;
    };
    usort($records, fn($a, $b) => [$order[$a['type']] ?? -1, $a['type'] === 'menu_link_content' ? $depth($a['uuid']) : 0] <=> [$order[$b['type']] ?? -1, $b['type'] === 'menu_link_content' ? $depth($b['uuid']) : 0]);

    // Replaced aliases of entities the export doesn't carry, first: their
    // text is free for the entities below.
    foreach ($replaced as $key => $entries) {
      if (isset($in_export[$key])) {
        continue;
      }
      [$type, $uuid] = explode(':', $key, 2);
      $target = in_array($type, static::ALLOWED, TRUE) ? $this->find($type, $uuid) : NULL;
      if ($target) {
        $this->planReplaced($entries, $target, "$type $uuid", '', $plan);
      }
      unset($replaced[$key]);
    }

    foreach ($records as $record) {
      $type = $record['type'];
      $name = "$type {$record['uuid']} (" . ($record['translations'][$record['langcode'] ?? '']['label'] ?? $record['filename'] ?? (isset($record['source']) ? '/' . $record['source'] : NULL) ?? $record['bundle'] ?? '') . ')';
      if (!in_array($type, static::ALLOWED, TRUE)) {
        $plan['refusals'][] = "$name: this import never writes $type.";
        continue;
      }
      if ($type === 'file') {
        $this->planFile($record, $name, $folder, $plan);
        continue;
      }
      if ($type === 'crop') {
        $this->planCrop($record, $name, $files, $plan);
        continue;
      }
      if ($type === 'redirect') {
        $this->planRedirect($record, $name, $plan);
        continue;
      }
      if ($type === 'menu_link_content' && ($problem = $this->menuProblem($record))) {
        $plan['refusals'][] = "$name: $problem";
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
      if (!$target && $type === 'media' && $record['bundle'] === 'remote_video') {
        // Its oEmbed thumbnail would be fetched inside the transaction, and
        // a rollback wouldn't remove the file.
        $plan['refusals'][] = "$name: the import doesn't create remote videos. Add it on this site by hand first.";
        continue;
      }
      if (($record['pathauto'] ?? 0) !== 0) {
        $plan['refusals'][] = "$name: pathauto makes its alias locally. Untick \"Generate automatic URL alias\" locally, save, and export again.";
        continue;
      }
      $key = "$type:{$record['uuid']}";
      $this->planAliases($record, $target ?: NULL, $name, $replaced[$key] ?? [], $plan);
      unset($replaced[$key]);
      $pathauto = $this->pathautoOn($record, $target ?: NULL);
      if (!$target) {
        if ($uid !== NULL) {
          array_push($plan['refusals'], ...$this->violations($record, NULL, $uid, $name));
        }
        $plan['records'][] = ['action' => 'create', 'record' => $record, 'target' => NULL, 'pathauto' => $pathauto];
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
        if ($pathauto) {
          $plan['records'][] = ['action' => 'update', 'record' => $record, 'target' => $target, 'pathauto' => TRUE, 'pathauto_only' => TRUE];
          $plan['lines'][] = "$name: turn pathauto off.";
        }
        else {
          $plan['records'][] = ['action' => isset($plan['aliases'][$key]) ? 'aliases' : 'unchanged', 'record' => $record, 'target' => $target];
        }
        continue;
      }
      if ($conflict = $this->conflict($record, $target)) {
        $plan['refusals'][] = "$name: $conflict Fields that differ: " . implode(', ', array_keys($diffs)) . '. Reconcile by hand, export again, and rerun.';
        continue;
      }
      if ($accepted = $this->accepted($record, $target)) {
        $plan['lines'][] = "$name: $accepted";
      }
      if ($uid !== NULL) {
        array_push($plan['refusals'], ...$this->violations($record, $target, $uid, $name));
      }
      $plan['records'][] = ['action' => 'update', 'record' => $record, 'target' => $target, 'pathauto' => $pathauto];
      foreach ($diffs as $field => $diff) {
        $plan['lines'][] = "$name: update $field" . ($type === 'commerce_product' ? ": $diff" : '.');
      }
      if ($pathauto) {
        $plan['lines'][] = "$name: turn pathauto off.";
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
    $current = $this->codec->revisionStamp($target);
    if (in_array($current, $record['history'], TRUE)) {
      return NULL;
    }
    $accept = $record['accept_target_revision'] ?? NULL;
    if ($accept === $current) {
      return NULL;
    }
    $last = end($record['history']);
    $message = sprintf('changed on this site since the local copy (revision %d of %s here, last local revision %d).', $current[0], $current[1] ? date('Y-m-d H:i', $current[1]) : '?', $last[0] ?? 0);
    if ($accept) {
      $message .= sprintf(' The manifest accepts revision %d of %s, not this one.', $accept[0], date('Y-m-d H:i:s', $accept[1]));
    }
    return $message;
  }

  /**
   * Returns the report line for a target revision the manifest accepts.
   */
  protected function accepted(array $record, ContentEntityInterface $target): ?string {
    $accept = $record['accept_target_revision'] ?? NULL;
    if (!$accept || $record['created_by_script'] || !$target->getEntityType()->isRevisionable()) {
      return NULL;
    }
    if ($this->codec->revisionStamp($target) === $accept) {
      return sprintf('the local copy replaces revision %d of %s here, which the manifest accepts.', $accept[0], date('Y-m-d H:i:s', $accept[1]));
    }
    return 'accept_target_revision isn\'t needed: this site is at a local revision.';
  }

  /**
   * Saves 1 record. Returns the fields it couldn't set yet.
   */
  protected function save(array $item, int $uid): array {
    $record = $item['record'];
    [$entity, $pending] = $this->build($record, $item['target'], $uid, !empty($item['pathauto']));
    if (!empty($item['pathauto_only']) && $entity->getEntityType()->isRevisionable()) {
      // Only pathauto's state changes: no new revision.
      $entity->setNewRevision(FALSE);
    }
    elseif ($entity->getEntityType()->isRevisionable()) {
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
  protected function build(array $record, ?ContentEntityInterface $entity, int $uid, bool $pathauto = FALSE): array {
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
      if ($pathauto) {
        // Never through the alias: see writeAliases().
        $translation->get('path')->pathauto = 0;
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
   * Plans 1 file: unchanged, create (maybe reusing bytes), or refused.
   */
  protected function planFile(array $record, string $name, ?string $folder, array &$plan): void {
    $uri = (string) $record['uri'];
    if (!str_starts_with($uri, static::SCHEME) || str_contains($uri, '..') || basename($uri) === '') {
      $plan['refusals'][] = "$name: the import only writes " . static::SCHEME . " files, not $uri.";
      return;
    }
    $target = $this->find('file', $record['uuid']);
    if ($target) {
      $here = $this->sha256($target->getFileUri());
      if ($target->getFileUri() !== $uri) {
        $plan['refusals'][] = "$name is at " . $target->getFileUri() . " on this site, not $uri. Reconcile by hand.";
      }
      elseif ($here === NULL) {
        $plan['refusals'][] = "$name: the file entity is here, but $uri has no bytes. Restore them by hand.";
      }
      elseif ($here !== $record['sha256']) {
        $plan['refusals'][] = "$name: the file at $uri differs on this site. Reconcile by hand.";
      }
      else {
        $plan['records'][] = ['action' => 'unchanged', 'record' => $record, 'target' => $target];
      }
      return;
    }
    $taken = $this->storage('file')->loadByProperties(['uri' => $uri]);
    if ($taken) {
      $plan['refusals'][] = "$name: another file (" . reset($taken)->uuid() . ") already has $uri on this site.";
      return;
    }
    $source = $this->source($record, $folder);
    if ($source === NULL || $this->sha256($source) === NULL) {
      $plan['refusals'][] = "$name: the export folder has no bytes for it (files/{$record['uuid']}/" . basename($uri) . ').';
      return;
    }
    if ($this->sha256($source) !== $record['sha256']) {
      $plan['refusals'][] = "$name: its bytes in the export folder don't match the export. Export again.";
      return;
    }
    $here = $this->sha256($uri);
    if ($here !== NULL && $here !== $record['sha256']) {
      $plan['refusals'][] = "$name: a different file is already at $uri on this site.";
      return;
    }
    $plan['records'][] = ['action' => 'create', 'record' => $record, 'target' => NULL, 'reuse' => $here !== NULL, 'source' => $source];
    $plan['lines'][] = "$name: create at $uri" . ($here !== NULL ? ', with the bytes already there.' : '.');
  }

  /**
   * Plans 1 crop: unchanged, update, create, or refused.
   */
  protected function planCrop(array $record, string $name, array $files, array &$plan): void {
    $file = $files[$record['file_uuid']] ?? NULL;
    if (!$file) {
      $plan['refusals'][] = "$name: its file {$record['file_uuid']} isn't in the export.";
      return;
    }
    $target = $this->find('crop', $record['uuid']);
    if ($target === FALSE) {
      $plan['refusals'][] = "$name is in this site's Trash. Restore or purge it by hand first.";
      return;
    }
    if (!$target) {
      $others = $this->storage('crop')->getQuery()->accessCheck(FALSE)->condition('type', $record['bundle'])->condition('uri', $file['uri'])->execute();
      if ($others) {
        $other = $this->storage('crop')->load(reset($others));
        $plan['refusals'][] = "$name: {$file['uri']} already has a {$record['bundle']} crop here (" . $other->uuid() . '). Delete 1 of them by hand first.';
        return;
      }
      $plan['records'][] = ['action' => 'create', 'record' => $record, 'target' => NULL];
      $plan['lines'][] = "$name: create, on {$file['uri']}.";
      return;
    }
    $diffs = [];
    foreach (['x', 'y', 'width', 'height'] as $field) {
      if ((int) $target->get($field)->value !== (int) $record[$field]) {
        $diffs[] = $field;
      }
    }
    if ($target->get('uri')->value !== $file['uri']) {
      $diffs[] = 'uri';
    }
    if (!$diffs) {
      $plan['records'][] = ['action' => 'unchanged', 'record' => $record, 'target' => $target];
      return;
    }
    if ($conflict = $this->conflict($record + ['created_by_script' => FALSE], $target)) {
      $plan['refusals'][] = "$name: $conflict Fields that differ: " . implode(', ', $diffs) . '. Reconcile by hand, export again, and rerun.';
      return;
    }
    $plan['records'][] = ['action' => 'update', 'record' => $record, 'target' => $target];
    $plan['lines'][] = "$name: update " . implode(', ', $diffs) . '.';
  }

  /**
   * Writes 1 file's bytes to its uri, never over another file.
   */
  protected function writeBytes(array $item, array &$written): void {
    $uri = $item['record']['uri'];
    $directory = dirname($uri);
    $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $this->fileSystem->copy($item['source'], $uri, FileExists::Error);
    $written[] = $uri;
    if ($this->sha256($uri) !== $item['record']['sha256']) {
      throw new \RuntimeException("$uri doesn't match the export after the copy.");
    }
  }

  /**
   * Deletes the files this run wrote, and nothing else.
   */
  protected function deleteWritten(array $written): void {
    foreach ($written as $uri) {
      $this->fileSystem->delete($uri);
    }
  }

  /**
   * Saves 1 new file entity: permanent, owned by the owner.
   */
  protected function saveFile(array $item, int $uid): array {
    $record = $item['record'];
    $file = $this->storage('file')->create([
      'uuid' => $record['uuid'],
      'uri' => $record['uri'],
      'filename' => $record['filename'],
      'filemime' => $record['filemime'],
      'uid' => $uid,
      'status' => 1,
    ]);
    $file->save();
    $this->ids["file:{$record['uuid']}"] = $file->id();
    return [];
  }

  /**
   * Saves 1 crop, on its file's id here.
   */
  protected function saveCrop(array $item, int $uid): array {
    $record = $item['record'];
    $file = $this->storage('file')->load($this->resolver(TRUE)('file', $record['file_uuid']));
    $crop = $item['target'] ?: $this->storage('crop')->create([
      'type' => $record['bundle'],
      'uuid' => $record['uuid'],
      'langcode' => $record['langcode'],
    ]);
    $crop->set('entity_type', 'file');
    $crop->set('entity_id', $file->id());
    $crop->set('uri', $file->getFileUri());
    foreach (['x', 'y', 'width', 'height'] as $field) {
      $crop->set($field, $record[$field]);
    }
    // Crop has no revision log interface: set its revision fields by name.
    $crop->setNewRevision(TRUE);
    $crop->set('revision_log', static::LOG);
    $crop->set('revision_uid', $uid);
    $crop->set('revision_timestamp', $this->time->getRequestTime());
    $crop->save();
    $this->ids["crop:{$record['uuid']}"] = $crop->id();
    return [];
  }

  /**
   * Returns the path of a file's bytes in the export folder, or NULL.
   */
  protected function source(array $record, ?string $folder): ?string {
    if ($folder === NULL || $folder === '' || !preg_match('/^[0-9a-f-]{36}$/', (string) $record['uuid'])) {
      return NULL;
    }
    return rtrim($folder, '/') . '/files/' . $record['uuid'] . '/' . basename($record['uri']);
  }

  /**
   * Returns the sha256 of a file or uri, or NULL when there are no bytes.
   */
  protected function sha256(string $path): ?string {
    $real = str_contains($path, '://') ? $this->fileSystem->realpath($path) : $path;
    return $real && is_file($real) ? hash_file('sha256', $real) : NULL;
  }

  /**
   * Validates a record as the owner would save it, and lists each problem.
   *
   * Runs as the --owner account, so text format access is checked as a
   * real editor's. Only the fields the import sets are checked. Fields that
   * point at entities this run creates are checked when they're saved.
   */
  protected function violations(array $record, ?ContentEntityInterface $target, int $uid, string $name): array {
    [$entity, $pending] = $this->build($record, $target ? clone $target : NULL, $uid, $this->pathautoOn($record, $target));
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
    if (!in_array($type, array_merge(static::ALLOWED, static::ALSO_WRITES, static::LOOKUP), TRUE)) {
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
   * Whether the save must turn pathauto off: always for a new entity (or
   * pathauto would make its own alias on insert), and when this site has
   * no state, or another one, for it.
   */
  protected function pathautoOn(array $record, ?ContentEntityInterface $target): bool {
    if (!array_key_exists('pathauto', $record) || !class_exists(PathautoState::class)) {
      return FALSE;
    }
    if (!$target) {
      return TRUE;
    }
    $state = $this->keyValue->get('pathauto_state.' . $target->getEntityTypeId())->get(PathautoState::getPathautoStateKey($target->id()));
    return $state === NULL || (int) $state !== PathautoState::SKIP;
  }

  /**
   * Plans the alias writes of 1 entity, per language.
   */
  protected function planAliases(array $record, ?ContentEntityInterface $target, string $name, array $replaced, array &$plan): void {
    $key = "{$record['type']}:{$record['uuid']}";
    $path = $target ? '/' . $target->toUrl()->getInternalPath() : NULL;
    $ops = [];
    foreach ($record['translations'] as $langcode => $values) {
      if (!array_key_exists('aliases', $values)) {
        continue;
      }
      $export = array_values($values['aliases']);
      $newest = $export ? end($export)['alias'] : NULL;
      $here = $path ? $this->aliasesHere($path, $langcode) : [];
      if ($path && $this->aliasesHere($path, 'und')) {
        $plan['refusals'][] = "$name: $path has a language-neutral alias here. Give it a language by hand first.";
        continue;
      }
      [$here, $deletes] = $this->replacedOps(array_filter($replaced, fn($entry) => $entry['langcode'] === $langcode), $here, $path, $name, $newest, $plan);

      // Pair each alias here with an export alias: by UUID, then by text.
      $index = array_flip(array_column($export, 'uuid'));
      $pairs = [];
      $free = [];
      foreach ($here as $id => $alias) {
        if (isset($index[$alias->uuid()])) {
          $pairs[$id] = $index[$alias->uuid()];
        }
        else {
          $free[$id] = $alias;
        }
      }
      $open = array_values(array_diff(array_keys($export), $pairs));
      foreach ($free as $id => $alias) {
        foreach ($open as $j => $i) {
          if ($export[$i]['alias'] === $alias->getAlias()) {
            $pairs[$id] = $i;
            unset($free[$id], $open[$j]);
            break;
          }
        }
      }
      $open = array_values($open);
      // A product the scripts made here: its 1 alias takes the export's.
      $script = NULL;
      if ($free && $open && !empty($record['created_by_script']) && $record['type'] === 'commerce_product') {
        if (count($free) > 1) {
          $plan['refusals'][] = "$name: " . count($free) . " aliases here in $langcode aren't in the export (" . implode(', ', array_map(fn($alias) => $alias->getAlias(), $free)) . '). Remove the extra ones by hand, or list them in replaced_aliases.';
          continue;
        }
        $script = key($free);
        $pairs[$script] = array_pop($open);
        $free = [];
      }
      if ($free) {
        foreach ($free as $alias) {
          $plan['refusals'][] = $export
            ? "$name: the alias " . $alias->getAlias() . " ($langcode) here isn't in the export. List it in replaced_aliases, or remove it by hand."
            : "$name: the alias " . $alias->getAlias() . " ($langcode) is here, and the export has no $langcode alias. Add the alias locally, or list it in replaced_aliases.";
        }
        continue;
      }
      // The newest alias here after the run must be the export's newest.
      ksort($pairs);
      $final = array_merge(array_values($pairs), $open);
      if ($export && end($final) !== count($export) - 1) {
        $plan['refusals'][] = "$name: the newest $langcode alias here would be " . $export[end($final)]['alias'] . ", not $newest. Reconcile by hand.";
        continue;
      }

      $writes = [];
      foreach ($pairs as $id => $i) {
        $alias = $here[$id];
        $to = $export[$i]['alias'];
        if ($alias->getAlias() === $to) {
          continue;
        }
        if ($taken = $this->aliasTaken($to, $langcode, $path, $plan)) {
          $plan['refusals'][] = "$name: $to ($langcode) is already the alias of $taken here.";
          continue 2;
        }
        $writes[] = ['op' => 'update', 'id' => $id, 'from' => $alias->getAlias(), 'alias' => $to, 'langcode' => $langcode];
        // Its old text is free after the run, for the taken and live checks.
        $plan['alias_freed'][$id] = TRUE;
        $plan['lines'][] = $id === $script
          ? "$name: update alias " . $alias->uuid() . ' from ' . $alias->getAlias() . " to $to (script-made product)."
          : "$name: update alias " . $alias->getAlias() . " to $to ($langcode).";
      }
      foreach ($open as $i) {
        $uuid = $export[$i]['uuid'];
        $to = $export[$i]['alias'];
        $other = $this->find('path_alias', $uuid);
        if ($other === FALSE) {
          $plan['refusals'][] = "$name: the alias $to ($langcode) is in this site's Trash as $uuid. Restore or purge it by hand first.";
          continue 2;
        }
        if ($other) {
          $plan['refusals'][] = "$name: the alias UUID $uuid is " . $other->getAlias() . ' for ' . $other->getPath() . ' here. Reconcile by hand.';
          continue 2;
        }
        if ($taken = $this->aliasTaken($to, $langcode, $path, $plan)) {
          $plan['refusals'][] = "$name: $to ($langcode) is already the alias of $taken here.";
          continue 2;
        }
        $writes[] = ['op' => 'create', 'uuid' => $uuid, 'alias' => $to, 'langcode' => $langcode];
        $plan['lines'][] = "$name: create alias $to ($langcode).";
      }
      foreach ($writes as $write) {
        $this->predictRedirects($write, $path, $plan);
      }
      array_push($ops, ...$deletes, ...$writes);
    }
    if ($ops) {
      $plan['aliases'][$key] = ['entity' => [$record['type'], $record['uuid']], 'ops' => $ops];
    }
  }

  /**
   * Plans the replaced aliases of an entity the export doesn't carry.
   */
  protected function planReplaced(array $entries, ContentEntityInterface $target, string $name, string $key, array &$plan): void {
    $path = '/' . $target->toUrl()->getInternalPath();
    foreach (array_unique(array_column($entries, 'langcode')) as $langcode) {
      [, $deletes] = $this->replacedOps(array_filter($entries, fn($entry) => $entry['langcode'] === $langcode), $this->aliasesHere($path, $langcode), $path, $name, NULL, $plan);
      foreach ($deletes as $delete) {
        $plan['aliases'][$key]['ops'][] = $delete;
      }
    }
  }

  /**
   * Returns the aliases here that aren't replaced, and the deletes.
   *
   * A replaced alias matches by UUID, or by its exact alias on the path in
   * its language. A listed UUID with another alias here is refused, so the
   * import never deletes the wrong row. One that's already gone is fine.
   */
  protected function replacedOps(array $entries, array $here, ?string $path, string $name, ?string $newest, array &$plan): array {
    $deletes = [];
    foreach ($here as $id => $alias) {
      foreach ($entries as $entry) {
        if ($alias->uuid() === $entry['uuid'] && $alias->getAlias() !== $entry['alias']) {
          $plan['refusals'][] = "$name: the replaced alias {$entry['uuid']} is " . $alias->getAlias() . " here, not {$entry['alias']}. Reconcile by hand.";
          unset($here[$id]);
          continue 2;
        }
        if ($alias->uuid() === $entry['uuid'] || $alias->getAlias() === $entry['alias']) {
          $deletes[] = ['op' => 'delete', 'id' => $id, 'alias' => $alias->getAlias(), 'langcode' => $entry['langcode'], 'path' => $path];
          $plan['alias_freed'][$id] = TRUE;
          $plan['lines'][] = "$name: delete alias " . $alias->getAlias() . " ({$entry['langcode']}) for $path" . ($newest ? ", replaced by $newest." : '.');
          unset($here[$id]);
          continue 2;
        }
      }
    }
    return [$here, $deletes];
  }

  /**
   * Lists what the redirect module does when an alias is written.
   *
   * Like redirect_path_alias_insert() and _update(): every redirect from the
   * new alias in its language is deleted, and a changed alias gets a
   * redirect from its old text, unless 1 matches it already.
   */
  protected function predictRedirects(array $write, ?string $path, array &$plan): void {
    $langcode = $write['langcode'];
    $plan['alias_added'][$langcode][mb_strtolower($write['alias'])] = $path ?? 'the new entity';
    if (!$this->entityTypeManager->hasDefinition('redirect')) {
      return;
    }
    $settings = $this->configFactory->get('redirect.settings');
    if ($write['op'] === 'update' && !$settings->get('auto_redirect')) {
      return;
    }
    $storage = $this->storage('redirect');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('redirect_source.path', ltrim($write['alias'], '/'))->condition('language', $langcode)->execute();
    foreach ($storage->loadMultiple($ids) as $redirect) {
      $plan['redirect_deletes'][$redirect->id()] = $redirect->uuid();
      $plan['lines'][] = 'Delete redirect ' . $write['alias'] . " ($langcode) -> " . $redirect->get('redirect_redirect')->uri . ' (' . $redirect->uuid() . '): the new alias replaces it.';
    }
    if ($write['op'] === 'update') {
      $from = $write['from'];
      $hashes = [Redirect::generateHash($from, [], $langcode), Redirect::generateHash($from, [], 'und')];
      if (!$storage->getQuery()->accessCheck(FALSE)->condition('hash', $hashes, 'IN')->condition('enabled', 1)->execute()) {
        $plan['auto_redirects'][Redirect::generateHash($from, [], $langcode)] = ['path' => $path, 'status_code' => (int) $settings->get('default_status_code')];
        $plan['lines'][] = "Add redirect $from ($langcode) -> $path: the redirect module makes it for the old alias.";
      }
    }
  }

  /**
   * Returns the live aliases of a path in 1 language here, oldest first.
   *
   * An entity query, so aliases in the Trash are left out.
   */
  protected function aliasesHere(string $path, string $langcode): array {
    $storage = $this->storage('path_alias');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('path', $path)->condition('langcode', $langcode)->sort('id')->execute();
    return $storage->loadMultiple($ids);
  }

  /**
   * Returns the path that already has an alias in a language, or NULL.
   */
  protected function aliasTaken(string $alias, string $langcode, ?string $path, array $plan): ?string {
    $storage = $this->storage('path_alias');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('alias', $alias)->condition('langcode', [$langcode, 'und'], 'IN')->execute();
    foreach ($storage->loadMultiple($ids) as $id => $other) {
      if (empty($plan['alias_freed'][$id]) && $other->getPath() !== $path) {
        return $other->getPath();
      }
    }
    $planned = $plan['alias_added'][$langcode][mb_strtolower($alias)] ?? NULL;
    return $planned !== NULL && $planned !== $path ? $planned : NULL;
  }

  /**
   * Returns the path a source is still the live alias of after the run.
   */
  protected function liveAlias(string $alias, string $langcode, array $plan): ?string {
    $query = $this->storage('path_alias')->getQuery()->accessCheck(FALSE)->condition('alias', $alias);
    if ($langcode !== 'und') {
      $query->condition('langcode', [$langcode, 'und'], 'IN');
    }
    foreach ($this->storage('path_alias')->loadMultiple($query->execute()) as $id => $row) {
      if (empty($plan['alias_freed'][$id])) {
        return $row->getPath();
      }
    }
    foreach ($plan['alias_added'] as $added_langcode => $aliases) {
      if (($langcode === 'und' || $added_langcode === $langcode) && isset($aliases[mb_strtolower($alias)])) {
        return $aliases[mb_strtolower($alias)];
      }
    }
    return NULL;
  }

  /**
   * Writes 1 entity's aliases: deletes, then updates, then creates.
   */
  protected function writeAliases(string $key, array $ops): void {
    if (!$ops) {
      return;
    }
    $storage = $this->storage('path_alias');
    $path = NULL;
    if ($key !== '') {
      [$type, $uuid] = explode(':', $key, 2);
      $entity = $this->storage($type)->load($this->resolver(TRUE)($type, $uuid));
      $path = '/' . $entity->toUrl()->getInternalPath();
    }
    $rank = ['delete' => 0, 'update' => 1, 'create' => 2];
    usort($ops, fn($a, $b) => $rank[$a['op']] <=> $rank[$b['op']]);
    foreach ($ops as $op) {
      if ($op['op'] === 'delete') {
        // A soft delete when Trash is on for aliases.
        $storage->load($op['id'])->delete();
      }
      elseif ($op['op'] === 'update') {
        $storage->load($op['id'])->setAlias($op['alias'])->save();
      }
      else {
        $storage->create(['uuid' => $op['uuid'], 'path' => $path, 'alias' => $op['alias'], 'langcode' => $op['langcode']])->save();
      }
    }
  }

  /**
   * Returns why a menu link can't be saved here, or NULL.
   */
  protected function menuProblem(array $record): ?string {
    $fields = $record['translations'][$record['langcode']]['fields'] ?? [];
    $menu = $fields['menu_name'][0]['value'] ?? NULL;
    if ($menu !== NULL && !$this->entityTypeManager->getStorage('menu')->load($menu)) {
      return "the menu $menu isn't on this site.";
    }
    $parent = (string) ($fields['parent'][0]['value'] ?? '');
    // A content link parent is checked with the other references.
    if ($parent !== '' && !str_starts_with($parent, 'menu_link_content:') && !$this->menuLinks->hasDefinition($parent)) {
      return "its parent $parent isn't a menu link on this site.";
    }
    return NULL;
  }

  /**
   * Plans 1 redirect: by UUID, then by its source and language.
   */
  protected function planRedirect(array $record, string $name, array &$plan): void {
    if (!$this->entityTypeManager->hasDefinition('redirect')) {
      $plan['refusals'][] = "$name: the redirect module isn't on.";
      return;
    }
    $source = '/' . $record['source'];
    $where = "$source ({$record['language']})";
    if ($live = $this->liveAlias($source, $record['language'], $plan)) {
      $plan['refusals'][] = "$name: $source is still an alias of $live here, so the redirect would never fire. List the alias in replaced_aliases.";
      return;
    }
    $target = $this->find('redirect', $record['uuid']);
    if ($target) {
      $diffs = [];
      $current = $this->redirectValues($target);
      foreach (['source', 'query', 'language', 'status_code', 'enabled', 'redirect'] as $field) {
        if ($current[$field] !== $record[$field]) {
          $diffs[] = $field;
        }
      }
      if (!$diffs) {
        $plan['records'][] = ['action' => 'unchanged', 'record' => $record, 'target' => $target];
        return;
      }
      $plan['records'][] = ['action' => 'update', 'record' => $record, 'target' => $target];
      $plan['lines'][] = "$name: update " . implode(', ', $diffs) . '.';
      return;
    }
    $hash = Redirect::generateHash($record['source'], $record['query'], $record['language']);
    $found = $this->storage('redirect')->loadByProperties(['hash' => $hash]);
    if ($existing = reset($found)) {
      if ($this->sameTarget($record, $existing)) {
        $plan['records'][] = ['action' => 'unchanged', 'record' => $record, 'target' => NULL];
        $plan['lines'][] = "$name: already here as " . $existing->uuid() . '.';
      }
      else {
        $plan['refusals'][] = "$name: a redirect from $where is already here (" . $existing->uuid() . '), to ' . $existing->get('redirect_redirect')->uri . '. Reconcile by hand.';
      }
      return;
    }
    if ($auto = $plan['auto_redirects'][$hash] ?? NULL) {
      if ($this->resolvedUri($record) === 'internal:' . $auto['path'] && $record['status_code'] === $auto['status_code']) {
        $plan['records'][] = ['action' => 'unchanged', 'record' => $record, 'target' => NULL];
        $plan['lines'][] = "$name: the alias change makes it.";
      }
      else {
        $plan['refusals'][] = "$name: the alias change makes a redirect from $where to {$auto['path']}, and this one is different. Reconcile by hand.";
      }
      return;
    }
    $plan['records'][] = ['action' => 'create', 'record' => $record, 'target' => NULL];
    $plan['lines'][] = "$name: create, $where.";
  }

  /**
   * Returns a redirect's values in the export's form.
   */
  protected function redirectValues(ContentEntityInterface $redirect): array {
    $source = $redirect->get('redirect_source')->first();
    return [
      'source' => (string) $source->path,
      'query' => $source->query ?: [],
      'language' => $redirect->language()->getId(),
      'status_code' => (int) $redirect->get('status_code')->value,
      'enabled' => (bool) $redirect->get('enabled')->value,
      'redirect' => $this->codec->encode($redirect->get('redirect_redirect')),
    ];
  }

  /**
   * Whether a redirect here goes where the record does, with its status.
   */
  protected function sameTarget(array $record, ContentEntityInterface $redirect): bool {
    $current = $this->redirectValues($redirect);
    return $current['redirect'] === $record['redirect'] && $current['status_code'] === $record['status_code'];
  }

  /**
   * Returns the record's target uri with ids here, or NULL.
   */
  protected function resolvedUri(array $record): ?string {
    try {
      return $this->codec->decode($record['redirect'], $this->resolver(FALSE))[0]['uri'] ?? NULL;
    }
    catch (\RuntimeException) {
      return NULL;
    }
  }

  /**
   * Saves 1 redirect, checking its source again first.
   */
  protected function saveRedirect(array $item): array {
    $record = $item['record'];
    $storage = $this->storage('redirect');
    $redirect = $item['target'] ?: $storage->create(['uuid' => $record['uuid']]);
    if ($redirect->isNew()) {
      // The alias writes ran just before: 1 may have made this redirect.
      $found = $storage->loadByProperties(['hash' => Redirect::generateHash($record['source'], $record['query'], $record['language'])]);
      if ($existing = reset($found)) {
        if ($this->sameTarget($record, $existing) || $this->resolvedUri($record) === $existing->get('redirect_redirect')->uri) {
          return [];
        }
        throw new \RuntimeException("A redirect from /{$record['source']} ({$record['language']}) appeared during the run, to another page.");
      }
    }
    $redirect->setSource($record['source'], $record['query']);
    $redirect->setLanguage($record['language']);
    $redirect->set('redirect_redirect', $this->codec->decode($record['redirect'], $this->resolver(TRUE)));
    $redirect->setStatusCode($record['status_code']);
    $redirect->set('enabled', $record['enabled']);
    $redirect->save();
    $this->ids["redirect:{$record['uuid']}"] = $redirect->id();
    return [];
  }

  /**
   * Shortens a value for the report.
   */
  protected function short(mixed $value): string {
    $text = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return '"' . Unicode::truncate(preg_replace('/\s+/', ' ', (string) $text), 60, FALSE, TRUE) . '"';
  }

}
