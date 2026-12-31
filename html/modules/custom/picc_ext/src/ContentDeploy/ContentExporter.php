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
  ];

  /**
   * Manifest sections the next review set adds (menus, redirects).
   */
  const LATER = ['menu_link_content', 'redirect'];

  /**
   * The only file scheme the export carries.
   */
  const SCHEME = 'public://';

  /**
   * Fields the next review sets add, or that are never carried.
   */
  const SKIPPED_FIELDS = ['path' => 'set 3 (aliases)'];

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
    $export = ['version' => 1, 'entities' => [], 'required' => [], 'report' => []];
    $references = [];

    foreach ($manifest['entities'] ?? [] as $section => $entries) {
      if (in_array($section, static::LATER, TRUE)) {
        $export['report'][] = sprintf('%s: %d entries left for a later review set.', $section, count($entries ?? []));
        continue;
      }
      if (!isset(static::SECTIONS[$section])) {
        throw new \RuntimeException("The manifest section \"$section\" isn't a type this export carries.");
      }
      $entity_type_id = static::SECTIONS[$section];
      foreach ($entries ?? [] as $entry) {
        $entity = $this->loadByUuid($entity_type_id, $entry['uuid']);
        $status_only = $section === 'node_status_only';
        $allowed = $status_only ? [] : ($fields[$entity_type_id . '.' . $entity->bundle()] ?? NULL);
        if ($allowed === NULL) {
          throw new \RuntimeException("The manifest has no field list for $entity_type_id." . $entity->bundle() . '.');
        }
        $export['entities'][] = $this->entity($entity, $allowed, $status_only, !empty($entry['created_by_script']), $references, $export['report']);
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
    foreach (array_keys($entity->getTranslationLanguages()) as $langcode) {
      $translation = $entity->getTranslation($langcode);
      $values = ['label' => (string) $translation->label(), 'fields' => []];
      if (!empty($keys['published'])) {
        $values['status'] = (bool) $translation->get($keys['published'])->value;
      }
      foreach ($allowed as $field_name) {
        if (isset(static::SKIPPED_FIELDS[$field_name])) {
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
