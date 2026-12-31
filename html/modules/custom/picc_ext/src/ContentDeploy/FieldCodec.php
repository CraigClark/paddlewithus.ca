<?php

namespace Drupal\picc_ext\ContentDeploy;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;

/**
 * Turns field values into a portable form, keyed by UUID, and back.
 *
 * Local ids differ on prod, so every reference to a content entity is
 * written as its entity type and UUID:
 * - entity reference, image and file items: target_uuid in place of
 *   target_id. A config entity target (a webform) keeps its machine name.
 * - link items: entity:node/12, internal:/node/12 and internal:/product/7
 *   become a uri with an {id} slot, plus the target's type and UUID.
 * Everything else is the item's stored values.
 *
 * The same form is used to compare a target's values with the export, so
 * "Nothing to change" is decided on UUIDs, not local ids.
 */
class FieldCodec {

  /**
   * Link paths that point at a content entity, by entity type.
   */
  const LINK_PATHS = [
    'node' => '/node/',
    'commerce_product' => '/product/',
    'media' => '/media/',
    'block_content' => '/block/',
  ];

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Returns a field's values in the portable form.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface $items
   *   The field.
   * @param array $references
   *   Collects every referenced entity as "type:uuid" => [type, uuid].
   *
   * @return array
   *   1 array per item.
   */
  public function encode(FieldItemListInterface $items, array &$references = []): array {
    $type = $items->getFieldDefinition()->getType();
    $out = [];
    foreach ($items as $item) {
      $value = $item->getValue();
      if (in_array($type, ['entity_reference', 'image', 'file'], TRUE)) {
        $target_type = $items->getFieldDefinition()->getSetting('target_type');
        $definition = $this->entityTypeManager->getDefinition($target_type, FALSE);
        if ($definition && $definition->entityClassImplements(ContentEntityInterface::class)) {
          $target = $item->entity;
          unset($value['target_id'], $value['entity']);
          if (!$target) {
            // A dangling reference: nothing to carry.
            continue;
          }
          $value = ['target_uuid' => $target->uuid(), 'target_type_id' => $target_type] + $value;
          $references[$target_type . ':' . $target->uuid()] = [$target_type, $target->uuid()];
        }
      }
      elseif ($type === 'link') {
        $value = $this->encodeLink($value, $references);
      }
      ksort($value);
      $out[] = $value;
    }
    return $out;
  }

  /**
   * Returns field values ready for $entity->set(), with ids on the target.
   *
   * @param array $values
   *   Items from encode().
   * @param callable $resolve
   *   fn(string $type, string $uuid): ?int, the id on the target.
   *
   * @throws \RuntimeException
   *   When a referenced UUID isn't on the target.
   */
  public function decode(array $values, callable $resolve): array {
    $out = [];
    foreach ($values as $value) {
      if (isset($value['target_uuid'])) {
        $target_type = $value['target_type_id'] ?? NULL;
        unset($value['target_type_id']);
        $value['target_id'] = $this->resolveOrFail($resolve, $target_type, $value['target_uuid']);
        unset($value['target_uuid']);
      }
      if (isset($value['uri_target'])) {
        [$target_type, $uuid] = $value['uri_target'];
        $value['uri'] = str_replace('{id}', (string) $this->resolveOrFail($resolve, $target_type, $uuid), $value['uri']);
        unset($value['uri_target']);
      }
      $out[] = $value;
    }
    return $out;
  }

  /**
   * Returns the field that holds a revision's time, or NULL.
   *
   * Most types name it in the revision_created metadata key. Crop has no
   * such key: its time is in revision_timestamp.
   */
  public function revisionTimeField(ContentEntityInterface $entity): ?string {
    $field = $entity->getEntityType()->getRevisionMetadataKey('revision_created');
    if ($field && $entity->hasField($field)) {
      return $field;
    }
    return $entity->hasField('revision_timestamp') ? 'revision_timestamp' : NULL;
  }

  /**
   * Returns [revision id, revision time] for the loaded revision.
   */
  public function revisionStamp(ContentEntityInterface $entity): array {
    $field = $this->revisionTimeField($entity);
    return [(int) $entity->getRevisionId(), $field ? (int) $entity->get($field)->value : NULL];
  }

  /**
   * Encodes 1 link item.
   */
  protected function encodeLink(array $value, array &$references): array {
    $uri = (string) ($value['uri'] ?? '');
    $target = NULL;
    if (preg_match('#^entity:([a-z_]+)/(\d+)(.*)$#', $uri, $match)) {
      $target = [$match[1], (int) $match[2], 'entity:' . $match[1] . '/{id}' . $match[3]];
    }
    else {
      foreach (static::LINK_PATHS as $entity_type => $path) {
        if (preg_match('#^internal:' . preg_quote($path, '#') . '(\d+)(?![\d/])(.*)$#', $uri, $match)) {
          $target = [$entity_type, (int) $match[1], 'internal:' . $path . '{id}' . $match[2]];
          break;
        }
      }
    }
    if ($target) {
      [$entity_type, $id, $template] = $target;
      $entity = $this->entityTypeManager->hasDefinition($entity_type) ? $this->entityTypeManager->getStorage($entity_type)->load($id) : NULL;
      if (!$entity) {
        throw new \RuntimeException("A link points at $entity_type $id, which doesn't exist.");
      }
      $value['uri'] = $template;
      $value['uri_target'] = [$entity_type, $entity->uuid()];
      $references[$entity_type . ':' . $entity->uuid()] = [$entity_type, $entity->uuid()];
    }
    return $value;
  }

  /**
   * Resolves a UUID or throws.
   */
  protected function resolveOrFail(callable $resolve, ?string $type, string $uuid): int|string {
    $id = $type ? $resolve($type, $uuid) : NULL;
    if ($id === NULL) {
      throw new \RuntimeException("$type $uuid is neither in the export nor on this site.");
    }
    return $id;
  }

}
