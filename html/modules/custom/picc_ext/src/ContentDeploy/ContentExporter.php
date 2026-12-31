<?php

namespace Drupal\picc_ext\ContentDeploy;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Symfony\Component\Process\Process;

/**
 * Writes the refresh content listed in a manifest to an export folder.
 *
 * Refresh H16. Run locally: drush picc-ext:content-export. The folder holds
 * content.json and files/<file uuid>/<name>, the bytes of every file the
 * carried media use. It holds unpublished pages and
 * board-review markup, and the repo is public: it must be outside the repo,
 * or in a folder git ignores outside html/ (deploy-exports/).
 *
 * Only the manifest's entities and allow-listed fields are written, keyed by
 * UUID (see FieldCodec). Each revisionable entity carries its local revision
 * history as [revision id, revision time] pairs, for the import's conflict
 * check.
 *
 * Media: every media a carried entity refers to is carried too, with every
 * translation (alt text is per language), using the manifest's field list
 * for its bundle. Each file those media use gets a record (uri, name, type,
 * sha256) and its bytes, and each crop on the file (the focal point) gets a
 * record of its own.
 *
 * Aliases (set 3): a carried entity with "path" in its field list carries
 * every live alias of its path, per language, oldest first (uuid and alias),
 * and its local pathauto state. Menu links carry their fields like other
 * types. Redirects carry their source, language, status and target. The
 * manifest's replaced_aliases (old aliases the import deletes) are carried
 * with their entity's UUID in place of the local path.
 */
class ContentExporter {

  /**
   * Manifest sections this version handles, by entity type.
   */
  const SECTIONS = [
    'node' => 'node',
    'node_status_only' => 'node',
    'block_content' => 'block_content',
    'commerce_product' => 'commerce_product',
    'media' => 'media',
    'menu_link_content' => 'menu_link_content',
  ];

  /**
   * Local paths that replaced aliases may name, by entity type.
   */
  const ALIAS_PATHS = ['node' => 'node', 'product' => 'commerce_product'];

  /**
   * The only file scheme the export carries.
   */
  const SCHEME = 'public://';

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly FieldCodec $codec,
    protected readonly FileSystemInterface $fileSystem,
    protected readonly string $root,
  ) {}

  /**
   * Builds the export from a manifest's YAML.
   *
   * @return array
   *   The export, and 'report' lines.
   *
   * @throws \RuntimeException
   *   When the manifest asks for something the export can't carry safely.
   */
  public function build(string $manifest_yaml): array {
    $manifest = Yaml::decode($manifest_yaml);
    $fields = $manifest['fields'] ?? [];
    $export = ['version' => 1, 'entities' => [], 'required' => [], 'replaced_aliases' => [], 'report' => []];
    $references = [];

    foreach ($manifest['entities'] ?? [] as $section => $entries) {
      if ($section === 'redirect') {
        foreach ($entries ?? [] as $entry) {
          $export['entities'][] = $this->redirect($this->loadByUuid('redirect', $entry['uuid']), $references);
        }
        continue;
      }
      if ($section === 'replaced_aliases') {
        foreach ($entries ?? [] as $entry) {
          $export['replaced_aliases'][] = $this->replacedAlias($entry);
        }
        continue;
      }
      if (!isset(static::SECTIONS[$section])) {
        throw new \RuntimeException("The manifest section \"$section\" isn't a type this export carries.");
      }
      $entity_type_id = static::SECTIONS[$section];
      foreach ($entries ?? [] as $entry) {
        $entity = $this->loadByUuid($entity_type_id, $entry['uuid']);
        $status_only = $section === 'node_status_only';
        // Types with 1 bundle (menu links) may use the type alone.
        $allowed = $status_only ? [] : ($fields[$entity_type_id . '.' . $entity->bundle()] ?? $fields[$entity_type_id] ?? NULL);
        if ($allowed === NULL) {
          throw new \RuntimeException("The manifest has no field list for $entity_type_id." . $entity->bundle() . '.');
        }
        $record = $this->entity($entity, $allowed, $status_only, !empty($entry['created_by_script']), $references, $export['report']);
        if (isset($entry['accept_target_revision'])) {
          $record['accept_target_revision'] = $this->acceptedRevision($entry['accept_target_revision'], $record, $entity);
        }
        $export['entities'][] = $record;
      }
    }

    $listed = [];
    foreach ($export['entities'] as $record) {
      $listed[$record['type'] . ':' . $record['uuid']] = TRUE;
    }
    $this->addMedia($export, $listed, $references, $fields);
    $this->addFiles($export, $listed, $references);
    foreach ($references as $key => $reference) {
      if (!isset($listed[$key])) {
        $export['required'][$key] = $reference;
      }
    }
    ksort($export['required']);
    $export['required'] = array_values($export['required']);
    return $export;
  }

  /**
   * Writes an export to a folder outside the repo.
   *
   * @throws \RuntimeException
   *   When the folder is inside the repo.
   */
  public function write(array $export, string $out): string {
    // Check before creating anything: the nearest folder that exists.
    $repo = realpath(dirname($this->root));
    $existing = $out;
    while (!file_exists($existing) && dirname($existing) !== $existing) {
      $existing = dirname($existing);
    }
    $base = realpath($existing);
    if ($base === FALSE || str_contains(substr($out, strlen($existing)), '..')) {
      throw new \RuntimeException("Can't use the folder $out.");
    }
    if ($repo && str_starts_with($base . '/', $repo . '/')) {
      $relative = substr($base . substr($out, strlen($existing)), strlen($repo) + 1);
      if (!$this->ignoredExportFolder($repo, $relative)) {
        throw new \RuntimeException('Write the export outside the repo, or in a folder git ignores outside html/ (deploy-exports/). It holds unpublished content, and the repo is public.');
      }
    }
    $this->fileSystem->prepareDirectory($out, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $real = realpath($out);
    unset($export['report']);
    // The bytes of each file, checked against the record after the copy.
    foreach ($export['entities'] as $record) {
      if ($record['type'] !== 'file') {
        continue;
      }
      $folder = $real . '/files/' . $record['uuid'];
      $this->fileSystem->prepareDirectory($folder, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $copy = $this->fileSystem->copy($record['uri'], $folder . '/' . basename($record['uri']), FileExists::Replace);
      if (hash_file('sha256', $copy) !== $record['sha256']) {
        throw new \RuntimeException("The copy of {$record['uri']} doesn't match the file.");
      }
    }
    return $this->fileSystem->saveData(Json::encode($export), $real . '/content.json', FileExists::Replace);
  }

  /**
   * Adds every referenced media the manifest doesn't list.
   */
  protected function addMedia(array &$export, array &$listed, array &$references, array $fields): void {
    do {
      $added = FALSE;
      foreach ($references as $key => [$type, $uuid]) {
        if ($type !== 'media' || isset($listed[$key])) {
          continue;
        }
        $media = $this->loadByUuid('media', $uuid);
        $allowed = $fields['media.' . $media->bundle()] ?? NULL;
        if ($allowed === NULL) {
          throw new \RuntimeException("The content uses media $uuid (" . $media->bundle() . '), and the manifest has no field list for media.' . $media->bundle() . '.');
        }
        $export['entities'][] = $this->entity($media, $allowed, FALSE, FALSE, $references, $export['report']);
        $listed[$key] = TRUE;
        $added = TRUE;
      }
    } while ($added);
  }

  /**
   * Adds a record for each referenced file, and for each crop on it.
   */
  protected function addFiles(array &$export, array &$listed, array $references): void {
    $count = 0;
    $bytes = 0;
    $crop_storage = $this->entityTypeManager->hasDefinition('crop') ? $this->entityTypeManager->getStorage('crop') : NULL;
    foreach ($references as $key => [$type, $uuid]) {
      if ($type !== 'file' || isset($listed[$key])) {
        continue;
      }
      $file = $this->loadByUuid('file', $uuid);
      $uri = $file->getFileUri();
      if (!str_starts_with($uri, static::SCHEME) || str_contains($uri, '..')) {
        throw new \RuntimeException("File $uuid is at $uri. The export only carries " . static::SCHEME . ' files.');
      }
      $real = $this->fileSystem->realpath($uri);
      if (!$real || !is_file($real)) {
        throw new \RuntimeException("File $uuid ($uri) has no bytes on this site.");
      }
      $export['entities'][] = [
        'type' => 'file',
        'uuid' => $uuid,
        'uri' => $uri,
        'filename' => $file->getFilename(),
        'filemime' => $file->getMimeType(),
        'size' => filesize($real),
        'sha256' => hash_file('sha256', $real),
      ];
      $listed[$key] = TRUE;
      $count++;
      $bytes += filesize($real);
      if (!$crop_storage) {
        continue;
      }
      $ids = $crop_storage->getQuery()->accessCheck(FALSE)->condition('entity_type', 'file')->condition('entity_id', $file->id())->sort('cid')->execute();
      foreach ($crop_storage->loadMultiple($ids) as $crop) {
        $export['entities'][] = [
          'type' => 'crop',
          'uuid' => $crop->uuid(),
          'bundle' => $crop->bundle(),
          'langcode' => $crop->language()->getId(),
          'history' => $this->history($crop),
          'file_uuid' => $uuid,
          'x' => (int) $crop->get('x')->value,
          'y' => (int) $crop->get('y')->value,
          'width' => (int) $crop->get('width')->value,
          'height' => (int) $crop->get('height')->value,
        ];
        $listed['crop:' . $crop->uuid()] = TRUE;
      }
    }
    if ($count) {
      $export['report'][] = sprintf('%d files, %s.', $count, ByteSizeMarkup::create($bytes));
    }
  }

  /**
   * Whether a folder in the repo is outside html/ and ignored by git.
   */
  protected function ignoredExportFolder(string $repo, string $relative): bool {
    $relative = trim($relative, '/');
    if ($relative === '' || $relative === 'html' || str_starts_with($relative, 'html/')) {
      return FALSE;
    }
    $process = new Process(['git', '-C', $repo, 'check-ignore', '-q', $relative . '/content.json']);
    $process->run();
    return $process->getExitCode() === 0;
  }

  /**
   * Returns a target revision the manifest accepts, as [revision id, time].
   *
   * The manifest gives the target's revision id and its time, for example
   * {rev: 399, time: '2026-12-16T20:14:43-05:00'}, with the offset. The import
   * then lets the local copy replace that revision, and only that one.
   */
  protected function acceptedRevision(mixed $accept, array $record, ContentEntityInterface $entity): array {
    $name = $record['type'] . ' ' . $record['uuid'];
    if (!is_array($accept) || !isset($accept['rev'], $accept['time']) || !is_int($accept['rev']) || $accept['rev'] < 1) {
      throw new \RuntimeException("$name: accept_target_revision needs rev (a revision id) and time, for example {rev: 399, time: '2026-12-16T20:14:43-05:00'}.");
    }
    if ($record['history'] === NULL || !$entity->getEntityType()->isRevisionable()) {
      throw new \RuntimeException("$name: accept_target_revision is only for types with revisions.");
    }
    // An unquoted ISO time comes out of the YAML as a timestamp.
    $time = $accept['time'];
    if (is_string($time)) {
      $parsed = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $time);
      if (!$parsed) {
        throw new \RuntimeException("$name: accept_target_revision time \"$time\" isn't an ISO time with its offset, for example 2026-12-16T20:14:43-05:00.");
      }
      $time = $parsed->getTimestamp();
    }
    if (!is_int($time)) {
      throw new \RuntimeException("$name: accept_target_revision time isn't an ISO time with its offset.");
    }
    $pair = [$accept['rev'], $time];
    if (in_array($pair, $record['history'], TRUE)) {
      throw new \RuntimeException("$name: revision {$accept['rev']} is a local revision, so it needs no accept_target_revision.");
    }
    return $pair;
  }

  /**
   * Returns 1 entity's record.
   */
  protected function entity(ContentEntityInterface $entity, array $allowed, bool $status_only, bool $created_by_script, array &$references, array &$report): array {
    $type = $entity->getEntityTypeId();
    $keys = $entity->getEntityType()->getKeys();
    $record = [
      'type' => $type,
      'bundle' => $entity->bundle(),
      'uuid' => $entity->uuid(),
      'langcode' => $entity->getUntranslated()->language()->getId(),
      'status_only' => $status_only,
      'created_by_script' => $created_by_script,
      'history' => $this->history($entity),
      'translations' => [],
    ];
    if (in_array('path', $allowed, TRUE) && ($state = $this->pathautoState($entity)) !== NULL) {
      $record['pathauto'] = $state;
    }
    foreach (array_keys($entity->getTranslationLanguages()) as $langcode) {
      $translation = $entity->getTranslation($langcode);
      $values = ['label' => (string) $translation->label(), 'fields' => []];
      if (!empty($keys['published'])) {
        $values['status'] = (bool) $translation->get($keys['published'])->value;
      }
      foreach ($allowed as $field_name) {
        if ($field_name === 'path') {
          $values['aliases'] = $this->aliases($translation, $langcode);
          continue;
        }
        if (!$translation->hasField($field_name)) {
          throw new \RuntimeException("$type " . $entity->id() . " has no field $field_name.");
        }
        $items = $translation->get($field_name);
        $definition = $items->getFieldDefinition();
        if ($definition->isComputed()) {
          throw new \RuntimeException("$field_name is computed, so there's nothing stored to carry. Take it out of the manifest.");
        }
        if ($field_name === 'layout_builder__layout') {
          if (!$items->isEmpty()) {
            throw new \RuntimeException("$type " . $entity->id() . ' has a Layout Builder override. This export doesn\'t carry overrides.');
          }
          continue;
        }
        $values['fields'][$field_name] = $this->codec->encode($items, $references);
        // A menu link's parent names a content link by UUID.
        if ($field_name === 'parent' && $type === 'menu_link_content' && preg_match('/^menu_link_content:([0-9a-f-]{36})$/', (string) $items->value, $match)) {
          $references['menu_link_content:' . $match[1]] = ['menu_link_content', $match[1]];
        }
        foreach ($items as $item) {
          foreach (['value', 'summary'] as $property) {
            if (is_string($item->$property ?? NULL)) {
              $this->scanHtml($item->$property, $references, $report, "$type " . $entity->id() . " $langcode $field_name");
            }
          }
        }
      }
      $record['translations'][$langcode] = $values;
    }
    return $record;
  }

  /**
   * Returns the live aliases of a translation's path, oldest first.
   *
   * @throws \RuntimeException
   *   When the path has a language-neutral alias: the import only writes
   *   aliases per language.
   */
  protected function aliases(ContentEntityInterface $translation, string $langcode): array {
    $path = '/' . $translation->toUrl()->getInternalPath();
    $storage = $this->entityTypeManager->getStorage('path_alias');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('path', $path)->condition('langcode', [$langcode, 'und'], 'IN')->sort('id')->execute();
    $aliases = [];
    foreach ($storage->loadMultiple($ids) as $alias) {
      if ($alias->language()->getId() === 'und') {
        throw new \RuntimeException("$path has a language-neutral alias (" . $alias->getAlias() . '). Give it a language first.');
      }
      $aliases[] = ['uuid' => $alias->uuid(), 'alias' => $alias->getAlias()];
    }
    return $aliases;
  }

  /**
   * Returns the entity's pathauto state, or NULL without pathauto.
   */
  protected function pathautoState(ContentEntityInterface $entity): ?int {
    if (!$entity->hasField('path') || !$entity->get('path')->getItemDefinition()->getPropertyDefinition('pathauto')) {
      return NULL;
    }
    return (int) $entity->get('path')->pathauto;
  }

  /**
   * Returns 1 redirect's record.
   */
  protected function redirect(ContentEntityInterface $redirect, array &$references): array {
    $source = $redirect->get('redirect_source')->first();
    return [
      'type' => 'redirect',
      'uuid' => $redirect->uuid(),
      'source' => (string) $source->path,
      'query' => $source->query ?: [],
      'language' => $redirect->language()->getId(),
      'status_code' => (int) $redirect->get('status_code')->value,
      'enabled' => (bool) $redirect->get('enabled')->value,
      'redirect' => $this->codec->encode($redirect->get('redirect_redirect'), $references),
    ];
  }

  /**
   * Returns 1 replaced alias, with its entity's UUID for the local path.
   */
  protected function replacedAlias(array $entry): array {
    if (!preg_match('#^/(node|product)/(\d+)$#', (string) ($entry['path'] ?? ''), $match) || !isset($entry['uuid'], $entry['alias'], $entry['langcode'])) {
      throw new \RuntimeException('A replaced alias needs uuid, path (/node/N or /product/N), alias and langcode.');
    }
    $type = static::ALIAS_PATHS[$match[1]];
    $entity = $this->entityTypeManager->getStorage($type)->load($match[2]);
    if (!$entity) {
      throw new \RuntimeException("The replaced alias {$entry['alias']} is for {$entry['path']}, which isn't on this site.");
    }
    return [
      'uuid' => $entry['uuid'],
      'entity' => [$type, $entity->uuid()],
      'alias' => $entry['alias'],
      'langcode' => $entry['langcode'],
    ];
  }

  /**
   * Returns [revision id, revision time] for every revision, oldest first.
   */
  protected function history(ContentEntityInterface $entity): ?array {
    $definition = $entity->getEntityType();
    if (!$entity instanceof RevisionableInterface || !$definition->isRevisionable()) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    $ids = $storage->getQuery()->accessCheck(FALSE)->allRevisions()->condition($definition->getKey('id'), $entity->id())->sort($definition->getKey('revision'))->execute();
    if (!$this->codec->revisionTimeField($entity)) {
      throw new \RuntimeException($entity->getEntityTypeId() . ' has revisions but no revision time, so the import can\'t check it for conflicts.');
    }
    $history = [];
    foreach (array_keys($ids) as $revision_id) {
      $history[] = $this->codec->revisionStamp($storage->loadRevision($revision_id));
    }
    return $history;
  }

  /**
   * Collects entity UUIDs from body HTML, and reports links with none.
   */
  protected function scanHtml(string $html, array &$references, array &$report, string $where): void {
    if (preg_match_all('/data-entity-type="([a-z_]+)"[^>]*?data-entity-uuid="([0-9a-f-]{36})"/', $html, $matches, PREG_SET_ORDER)) {
      foreach ($matches as [, $type, $uuid]) {
        $references[$type . ':' . $uuid] = [$type, $uuid];
      }
    }
    if (preg_match_all('/block_content:([0-9a-f-]{36})/', html_entity_decode($html), $matches)) {
      foreach ($matches[1] as $uuid) {
        $references['block_content:' . $uuid] = ['block_content', $uuid];
      }
    }
    if (preg_match_all('#<a\b(?![^>]*data-entity-uuid)[^>]*href="/(?:node|product)/\d+[^"]*"#', $html, $matches)) {
      foreach ($matches[0] as $tag) {
        $report[] = "$where: a link with no UUID, which breaks if the id differs on the target: $tag";
      }
    }
  }

  /**
   * Loads an entity by UUID, or throws.
   */
  protected function loadByUuid(string $entity_type_id, string $uuid): ContentEntityInterface {
    $found = $this->entityTypeManager->getStorage($entity_type_id)->loadByProperties(['uuid' => $uuid]);
    $entity = reset($found);
    if (!$entity instanceof ContentEntityInterface) {
      throw new \RuntimeException("$entity_type_id $uuid isn't on this site (or it's in the Trash).");
    }
    return $entity;
  }

}
