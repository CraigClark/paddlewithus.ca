<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\crop\Entity\Crop;
use Drupal\crop\Entity\CropType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\Entity\Media;
use Drupal\media\MediaInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests media, files and crops in the content deploy (refresh H16 set 2).
 *
 * 1 database plays both sides. The export is taken, then the media, its
 * file (and bytes) and its crop are deleted, which is what prod lacks. The
 * page stays: it's on prod already, and only its media reference changes.
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class ContentDeployMediaTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'file', 'image',
    'media', 'crop', 'language', 'content_translation', 'picc_ext',
    'picc_ext_deploy_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * The account that owns new content.
   */
  const OWNER = 'do-not-leak';

  /**
   * Where the media's bytes live.
   */
  const URI = 'public://2026-12/canoe-kids.png';

  /**
   * The account that owns new content.
   */
  protected User $owner;

  /**
   * The page that shows the media.
   */
  protected NodeInterface $page;

  /**
   * The media, before the "prod" side deletes it.
   */
  protected MediaInterface $media;

  /**
   * Its file.
   */
  protected FileInterface $file;

  /**
   * Its focal point.
   */
  protected Crop $crop;

  /**
   * The export folder, outside the repo.
   */
  protected string $out;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('crop');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'filter', 'file', 'image', 'media', 'language', 'crop']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    User::create(['name' => 'admin'])->save();
    $this->owner = User::create(['name' => static::OWNER]);
    $this->owner->save();

    CropType::create(['id' => 'focal_point', 'label' => 'Focal point'])->save();
    $this->createMediaType('image', ['id' => 'image']);
    // Alt text is per language, the file is shared.
    $field = FieldConfig::loadByName('media', 'image', 'field_media_image');
    $field->setTranslatable(TRUE)->save();
    $this->container->get('content_translation.manager')->setEnabled('media', 'image', TRUE);

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_page_primary_image', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'media']])->save();
    FieldConfig::create(['field_name' => 'field_page_primary_image', 'entity_type' => 'node', 'bundle' => 'page'])->save();

    $file_system = $this->container->get('file_system');
    $directory = 'public://2026-12';
    $file_system->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $file_system->copy($this->root . '/core/tests/fixtures/files/image-1.png', static::URI);
    $this->file = File::create(['uri' => static::URI, 'filename' => 'canoe-kids.png', 'uid' => 1, 'status' => 1]);
    $this->file->save();
    $this->media = Media::create([
      'bundle' => 'image',
      'name' => 'Canoe Kids',
      'uid' => 1,
      'field_media_image' => ['target_id' => $this->file->id(), 'alt' => 'Kids paddle a canoe'],
    ]);
    $this->media->addTranslation('fr', [
      'name' => 'Canoë Kids',
      'uid' => 1,
      'field_media_image' => ['target_id' => $this->file->id(), 'alt' => 'Des enfants pagaient en canot'],
    ]);
    $this->media->save();
    $this->crop = Crop::create(['type' => 'focal_point', 'entity_type' => 'file', 'entity_id' => $this->file->id(), 'uri' => static::URI, 'x' => 10, 'y' => 20, 'width' => 0, 'height' => 0, 'revision_timestamp' => 1000]);
    $this->crop->save();
    $this->page = Node::create(['type' => 'page', 'title' => 'Camps', 'uid' => 1, 'field_page_primary_image' => $this->media->id()]);
    $this->page->save();

    $this->out = sys_get_temp_dir() . '/picc-deploy-' . $this->randomMachineName();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->container->get('file_system')->deleteRecursive($this->out);
    parent::tearDown();
  }

  /**
   * Exports the page and writes the folder.
   */
  protected function export(): array {
    $manifest = "fields:\n  node.page: [field_page_primary_image]\n  media.image: [name, field_media_image]\nentities:\n  node:\n    - uuid: " . $this->page->uuid() . "\n";
    $exporter = $this->container->get('picc_ext.content_exporter');
    $export = $exporter->build($manifest);
    $exporter->write($export, $this->out);
    return $export;
  }

  /**
   * Deletes the media, its file and bytes, and its crop: prod lacks them.
   */
  protected function deleteOnProd(): void {
    $this->crop->delete();
    $this->media->delete();
    $this->file->delete();
    $this->assertFileDoesNotExist(static::URI);
  }

  /**
   * Runs the import from the export folder.
   */
  protected function import(array $export, bool $apply = FALSE): array {
    foreach (['node', 'media', 'file', 'crop'] as $type) {
      $this->container->get('entity_type.manager')->getStorage($type)->resetCache();
    }
    return $this->container->get('picc_ext.content_importer')->run($export, $apply, static::OWNER, $this->out);
  }

  /**
   * Turns maintenance mode on.
   */
  protected function maintenance(): void {
    $this->container->get('state')->set('system.maintenance_mode', TRUE);
  }

  /**
   * Returns how many entities of a type there are.
   */
  protected function entityCount(string $type): int {
    return (int) $this->container->get('entity_type.manager')->getStorage($type)->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Returns the entity of a type with a UUID, or NULL.
   */
  protected function byUuid(string $type, string $uuid) {
    return $this->container->get('entity.repository')->loadEntityByUuid($type, $uuid);
  }

  /**
   * A page's media comes across with both languages, its file and its crop.
   */
  public function testRoundTrip(): void {
    $export = $this->export();
    $types = array_column($export['entities'], 'type');
    sort($types);
    $this->assertSame(['crop', 'file', 'media', 'node'], $types);
    $media_record = $export['entities'][array_search('media', array_column($export['entities'], 'type'))];
    $this->assertSame('Des enfants pagaient en canot', $media_record['translations']['fr']['fields']['field_media_image'][0]['alt']);
    $this->assertContains('1 files, ' . ByteSizeMarkup::create(filesize(static::URI)) . '.', $export['report']);
    $bytes = file_get_contents(static::URI);
    $this->assertSame($bytes, file_get_contents($this->out . '/files/' . $this->file->uuid() . '/canoe-kids.png'));
    $uuids = ['file' => $this->file->uuid(), 'media' => $this->media->uuid(), 'crop' => $this->crop->uuid()];
    $this->deleteOnProd();

    // The dry run says what it would write, and writes nothing.
    $lines = $this->import($export);
    $this->assertContains('1 files to write, ' . ByteSizeMarkup::create(strlen($bytes)) . '.', $lines);
    $this->assertSame('4 entities to create or update. Nothing saved: run again with --apply.', end($lines));
    $this->assertFileDoesNotExist(static::URI);
    $this->assertSame(0, $this->entityCount('file'));
    $this->assertSame(0, $this->entityCount('media'));
    $this->assertSame(0, $this->entityCount('crop'));

    $this->maintenance();
    picc_ext_deploy_test_writes(TRUE);
    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 4 entities.', end($lines), implode("\n", $lines));
    $writes = array_unique(picc_ext_deploy_test_writes());
    $this->assertEmpty(array_diff($writes, ['save file', 'save crop', 'save media', 'save node']), implode(', ', $writes));

    // The file: same place and bytes, permanent, owned by the owner, used.
    $file = $this->byUuid('file', $uuids['file']);
    $this->assertSame(static::URI, $file->getFileUri());
    $this->assertSame($bytes, file_get_contents(static::URI));
    $this->assertSame(strlen($bytes), (int) $file->getSize());
    $this->assertTrue($file->isPermanent());
    $this->assertSame((int) $this->owner->id(), (int) $file->getOwnerId());
    $usage = $this->container->get('file.usage')->listUsage($file);
    $media = $this->byUuid('media', $uuids['media']);
    $this->assertArrayHasKey($media->id(), $usage['file']['media']);

    // The crop points at the new file id.
    $crop = $this->byUuid('crop', $uuids['crop']);
    $this->assertSame((int) $file->id(), (int) $crop->get('entity_id')->value);
    $this->assertSame([10, 20], [(int) $crop->get('x')->value, (int) $crop->get('y')->value]);

    // The media, in both languages, owned by the owner.
    $this->assertSame('Kids paddle a canoe', $media->get('field_media_image')->alt);
    $this->assertSame((int) $file->id(), (int) $media->get('field_media_image')->target_id);
    $this->assertSame('Canoë Kids', $media->getTranslation('fr')->label());
    $this->assertSame('Des enfants pagaient en canot', $media->getTranslation('fr')->get('field_media_image')->alt);
    $this->assertSame((int) $this->owner->id(), (int) $media->getOwnerId());

    // The page uses the media's new id.
    $page = Node::load($this->page->id());
    $this->assertSame((int) $media->id(), (int) $page->get('field_page_primary_image')->target_id);

    $lines = $this->import($export);
    $this->assertSame('Nothing to change.', end($lines));
  }

  /**
   * A failure in the transaction removes the files this run wrote, only.
   */
  public function testRollback(): void {
    $export = $this->export();
    $this->deleteOnProd();
    $this->maintenance();
    $this->container->get('state')->set('picc_ext_deploy_test.fail_node', TRUE);

    $lines = $this->import($export, TRUE);
    $this->assertStringStartsWith('FAILED, rolled back: ', $lines[count($lines) - 2]);
    $this->assertSame('Nothing saved.', end($lines));
    $this->assertFileDoesNotExist(static::URI);
    $this->assertSame(0, $this->entityCount('file'));
    $this->assertSame(0, $this->entityCount('media'));
    $this->assertSame(0, $this->entityCount('crop'));

    // Bytes left by a run that stopped part way are reused, and kept.
    copy($this->out . '/files/' . $export['entities'][array_search('file', array_column($export['entities'], 'type'))]['uuid'] . '/canoe-kids.png', $this->container->get('file_system')->realpath(static::URI));
    $lines = $this->import($export);
    $this->assertMatchesRegularExpression('/: create at public:\/\/2026-12\/canoe-kids\.png, with the bytes already there\.$/', implode("\n", preg_grep('/^file /', $lines)));
    $lines = $this->import($export, TRUE);
    $this->assertSame('Nothing saved.', end($lines));
    $this->assertFileExists(static::URI);

    $this->container->get('state')->set('picc_ext_deploy_test.fail_node', FALSE);
    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 4 entities.', end($lines), implode("\n", $lines));
  }

  /**
   * Files that would clash, or bytes that don't match, are refused.
   */
  public function testFileRefusals(): void {
    $export = $this->export();
    $uuid = $this->file->uuid();
    $source = $this->out . '/files/' . $uuid . '/canoe-kids.png';
    $real = $this->container->get('file_system')->realpath(static::URI);

    // Same UUID, other bytes.
    file_put_contents($real, 'other bytes');
    $this->assertContains("REFUSED: file $uuid (canoe-kids.png): the file at " . static::URI . ' differs on this site. Reconcile by hand.', $this->import($export));

    // The uri belongs to another file.
    $this->deleteOnProd();
    copy($source, $real);
    $other = File::create(['uri' => static::URI, 'filename' => 'canoe-kids.png', 'status' => 1]);
    $other->save();
    $this->assertContains("REFUSED: file $uuid (canoe-kids.png): another file (" . $other->uuid() . ') already has ' . static::URI . ' on this site.', $this->import($export));
    $other->delete();

    // Other bytes at the uri, with no file entity.
    file_put_contents($real, 'other bytes');
    $this->assertContains("REFUSED: file $uuid (canoe-kids.png): a different file is already at " . static::URI . ' on this site.', $this->import($export));
    unlink($real);

    // The export's bytes are corrupt, or missing.
    $good = file_get_contents($source);
    file_put_contents($source, 'short');
    $this->assertContains("REFUSED: file $uuid (canoe-kids.png): its bytes in the export folder don't match the export. Export again.", $this->import($export));
    unlink($source);
    $this->assertContains("REFUSED: file $uuid (canoe-kids.png): the export folder has no bytes for it (files/$uuid/canoe-kids.png).", $this->import($export));
    file_put_contents($source, $good);

    // Only public files, with no way out of the folder.
    $bad = $export;
    foreach ($bad['entities'] as &$record) {
      if ($record['type'] === 'file') {
        $record['uri'] = 'private://../canoe-kids.png';
      }
    }
    $this->assertContains("REFUSED: file $uuid (canoe-kids.png): the import only writes public:// files, not private://../canoe-kids.png.", $this->import($bad));

    $this->assertSame(0, $this->entityCount('file'));
    $this->assertFileDoesNotExist(static::URI);
  }

  /**
   * A new remote video is refused: its oEmbed thumbnail would be fetched
   * inside the transaction, and a rollback wouldn't remove the file.
   */
  public function testNewRemoteVideoRefused(): void {
    $export = $this->export();
    $this->deleteOnProd();
    foreach ($export['entities'] as &$record) {
      if ($record['type'] === 'media') {
        $record['bundle'] = 'remote_video';
        $name = "media {$record['uuid']} (" . $record['translations'][$record['langcode']]['label'] . ')';
      }
    }
    unset($record);
    $this->assertContains("REFUSED: $name: the import doesn't create remote videos. Add it on this site by hand first.", $this->import($export));
    $this->assertSame(0, $this->entityCount('media'));
  }

  /**
   * A crop changed on prod is a conflict, a 2nd crop on 1 file is refused.
   */
  public function testCrops(): void {
    // Locally the focal point moved, in a new revision.
    $this->crop->setNewRevision(TRUE);
    $this->crop->set('x', 50);
    $this->crop->set('revision_timestamp', 2000);
    $this->crop->save();
    $export = $this->export();
    $record = $export['entities'][array_search('crop', array_column($export['entities'], 'type'))];
    $this->assertCount(2, $record['history']);
    $this->assertSame(2000, $record['history'][1][1]);

    // Prod still has the copied revision.
    $storage = $this->container->get('entity_type.manager')->getStorage('crop');
    $copy = $storage->loadRevision($record['history'][0][0]);
    $copy->isDefaultRevision(TRUE);
    $copy->setNewRevision(FALSE);
    $copy->save();
    $name = 'crop ' . $this->crop->uuid() . ' (focal_point)';

    // The same revision id with another time: changed on prod.
    $storage->resetCache();
    $crop = $storage->load($this->crop->id());
    $crop->set('x', 70);
    $crop->set('revision_timestamp', 3000);
    $crop->setNewRevision(FALSE);
    $crop->save();
    $lines = $this->import($export);
    $this->assertMatchesRegularExpression('/^REFUSED: ' . preg_quote($name, '/') . ': changed on this site since the local copy .*Fields that differ: x\./m', implode("\n", $lines));

    // As copied: the crop is updated.
    $crop->set('x', 10);
    $crop->set('revision_timestamp', 1000);
    $crop->save();
    $this->assertContains("$name: update x.", $this->import($export));
    $this->maintenance();
    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 1 entities.', end($lines), implode("\n", $lines));
    $storage->resetCache();
    $crop = $storage->load($this->crop->id());
    $this->assertSame(50, (int) $crop->get('x')->value);

    // Prod has another focal point on the file.
    $crop->delete();
    $other = Crop::create(['type' => 'focal_point', 'entity_type' => 'file', 'entity_id' => $this->file->id(), 'uri' => static::URI, 'x' => 1, 'y' => 1]);
    $other->save();
    $this->assertContains("REFUSED: $name: " . static::URI . ' already has a focal_point crop here (' . $other->uuid() . '). Delete 1 of them by hand first.', $this->import($export));
  }

}
