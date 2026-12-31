<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\Component\Serialization\Json;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_stock_local\Entity\StockLocation;
use Drupal\profile\Entity\Profile;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\commerce\Kernel\CommerceKernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the content export and import commands (refresh H16).
 *
 * 1 database plays both sides. "Prod" is the state an entity had at the
 * copy (its first revision). "Local" is the edit after it. The export is
 * taken from local, then the entity is put back to its copied revision
 * without a new revision, which is what prod holds.
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class ContentDeployTest extends CommerceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node', 'block', 'block_content', 'text', 'filter', 'field', 'link', 'language',
    'content_translation', 'commerce_product', 'entity_reference_revisions',
    'profile', 'state_machine', 'commerce_order', 'commerce_number_pattern',
    'commerce_stock', 'commerce_stock_local', 'picc_ext', 'picc_ext_deploy_test',
  ];

  /**
   * {@inheritdoc}
   *
   * The test's own fields skip the text module's per-type defaults.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * The owner's name. It must never show in any output.
   */
  const OWNER = 'do-not-leak';

  /**
   * The page the round trip edits.
   */
  protected NodeInterface $page;

  /**
   * The page the banner button points at.
   */
  protected NodeInterface $target;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('block_content');
    $this->installEntitySchema('commerce_product');
    $this->installEntitySchema('commerce_product_variation');
    $this->installSchema('node', ['node_access']);
    $this->installEntitySchema('profile');
    $this->installEntitySchema('commerce_order');
    $this->installEntitySchema('commerce_order_item');
    $this->installEntitySchema('commerce_stock_location');
    $this->installSchema('commerce_stock_local', ['commerce_stock_transaction_type', 'commerce_stock_transaction', 'commerce_stock_location_level']);
    $this->installConfig(['filter', 'language', 'commerce_product', 'profile', 'commerce_order', 'commerce_stock', 'commerce_stock_local']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    User::create(['name' => static::OWNER])->save();
    // 1 row in each table the import must never change.
    $customer = User::create(['name' => 'customer']);
    $customer->save();
    Profile::create(['type' => 'customer', 'uid' => $customer->id()])->save();
    Order::create(['type' => 'default', 'store_id' => $this->store->id(), 'uid' => $customer->id(), 'mail' => 'customer@example.com', 'state' => 'draft'])->save();
    StockLocation::create(['name' => 'Shed', 'status' => 1, 'type' => 'default'])->save();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    $fields = [
      ['node', 'page', 'body', 'text_with_summary', TRUE],
      ['node', 'page', 'field_banner_primary', 'link', TRUE],
      ['node', 'page', 'field_show_toc', 'boolean', FALSE],
      ['node', 'page', 'field_banner', 'boolean', FALSE],
      ['block_content', 'basic', 'body', 'text_with_summary', TRUE],
      ['commerce_product', 'default', 'field_location', 'string', TRUE],
    ];
    foreach ($fields as [$entity_type, $bundle, $name, $type, $translatable]) {
      if (!FieldStorageConfig::loadByName($entity_type, $name)) {
        FieldStorageConfig::create(['field_name' => $name, 'entity_type' => $entity_type, 'type' => $type])->save();
      }
      FieldConfig::create(['field_name' => $name, 'entity_type' => $entity_type, 'bundle' => $bundle, 'translatable' => $translatable])->save();
    }
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);

    $this->target = Node::create(['type' => 'page', 'title' => 'Sprint', 'uid' => 1]);
    $this->target->save();
    // The copied revision, with a time in the past.
    $this->page = Node::create([
      'type' => 'page',
      'title' => 'Camps',
      'uid' => 1,
      'revision_timestamp' => 1000,
      'body' => ['value' => '<p>Old</p>', 'format' => 'plain_text'],
    ]);
    $this->page->save();
  }

  /**
   * Makes the local edit: new text, a French translation, a banner link.
   */
  protected function editLocally(): void {
    $this->page->setNewRevision(TRUE);
    $this->page->setRevisionCreationTime(2000);
    $this->page->set('body', ['value' => '<p>New <a href="/node/' . $this->target->id() . '" data-entity-type="node" data-entity-uuid="' . $this->target->uuid() . '">sprint</a></p>', 'format' => 'plain_text']);
    $this->page->set('field_banner_primary', ['uri' => 'entity:node/' . $this->target->id(), 'title' => 'Go']);
    $this->page->set('field_show_toc', TRUE);
    $this->page->addTranslation('fr', ['title' => 'Camps FR', 'body' => ['value' => '<p>Nouveau</p>', 'format' => 'plain_text']]);
    $this->page->save();
  }

  /**
   * Puts the page back to its copied revision, as prod holds it.
   */
  protected function revertToCopy(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $first = min(array_keys($storage->getQuery()->accessCheck(FALSE)->allRevisions()->condition('nid', $this->page->id())->execute()));
    $copy = $storage->loadRevision($first);
    $copy->isDefaultRevision(TRUE);
    $copy->setNewRevision(FALSE);
    $copy->setSyncing(TRUE);
    $copy->save();
    $storage->resetCache();
  }

  /**
   * Returns the export for a manifest of the page (and optional extras).
   */
  protected function export(string $extra = ''): array {
    $manifest = "version: 1\nfields:\n  node.page: [body, field_banner_primary, field_show_toc]\n  block_content.basic: [body]\n  commerce_product.default: [field_location]\nentities:\n  node:\n    - uuid: " . $this->page->uuid() . "\n" . $extra;
    return $this->container->get('picc_ext.content_exporter')->build($manifest);
  }

  /**
   * Runs the import.
   */
  protected function import(array $export, bool $apply = FALSE): array {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    return $this->container->get('picc_ext.content_importer')->run($export, $apply, static::OWNER);
  }

  /**
   * Returns the page's revision count.
   */
  protected function revisions(): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('node')->getQuery()->accessCheck(FALSE)->allRevisions()->condition('nid', $this->page->id())->count()->execute();
  }

  /**
   * Turns maintenance mode on.
   */
  protected function maintenance(): void {
    $this->container->get('state')->set('system.maintenance_mode', TRUE);
  }

  /**
   * Update in 2 languages with a link remapped by UUID, then a rerun.
   */
  public function testRoundTrip(): void {
    $this->editLocally();
    $export = $this->export();
    $first = (int) $this->page->getLoadedRevisionId() - 1;
    $this->assertSame([$first, $first + 1], array_column($export['entities'][0]['history'], 0));
    $this->assertSame(['node', $this->target->uuid()], $export['required'][0]);
    $this->revertToCopy();

    // The banner's target has another id on "prod": same UUID, new id.
    $uuid = $this->target->uuid();
    $this->target->delete();
    $this->target = Node::create(['type' => 'page', 'title' => 'Sprint', 'uuid' => $uuid]);
    $this->target->save();

    // The dry run writes nothing.
    $before = $this->revisions();
    $lines = $this->import($export);
    $this->assertSame('1 entities to create or update. Nothing saved: run again with --apply.', end($lines));
    $this->assertContains('The --owner account is uid ' . user_load_by_name(static::OWNER)->id() . '.', $lines);
    $this->assertContains('node ' . $this->page->uuid() . ' (Camps): update en field_banner_primary.', $lines);
    $this->assertSame($before, $this->revisions());

    // --apply needs maintenance mode.
    $lines = $this->import($export, TRUE);
    $this->assertSame('REFUSED: put the site in maintenance mode and take a database snapshot first.', $lines[count($lines) - 2]);
    $this->assertSame($before, $this->revisions());

    $this->maintenance();
    picc_ext_deploy_test_writes(TRUE);
    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 1 entities.', end($lines));
    $this->assertSame($before + 1, $this->revisions());
    $page = Node::load($this->page->id());
    $this->assertSame('entity:node/' . $this->target->id(), $page->get('field_banner_primary')->uri);
    $this->assertStringContainsString('New', $page->get('body')->value);
    $this->assertTrue($page->hasTranslation('fr'));
    $this->assertSame('Camps FR', $page->getTranslation('fr')->label());
    $this->assertSame('Refresh content deploy', $page->getRevisionLogMessage());
    // Updates keep the owner. The revision, and a new translation, are the
    // owner's.
    $owner = (int) user_load_by_name(static::OWNER)->id();
    $this->assertSame($owner, (int) $page->getTranslation('fr')->getOwnerId());
    $this->assertSame('1', $page->getOwnerId());
    $this->assertSame($owner, (int) $page->getRevisionUserId());
    $this->assertSame(['save node'], array_values(array_unique(picc_ext_deploy_test_writes())));

    // A rerun has nothing to do, and isn't a conflict.
    $lines = $this->import($export, TRUE);
    $this->assertSame('Nothing to change.', end($lines));
    $this->assertCount(2, $lines);

    // On prod the stored href of a UUID link can hold another node id.
    // entity_links rebuilds it from the UUID, so it isn't a change.
    $page = Node::load($this->page->id());
    $page->set('body', ['value' => preg_replace('#href="/node/\d+"#', 'href="/node/999"', $page->get('body')->value), 'format' => 'plain_text']);
    $page->setNewRevision(FALSE);
    $page->setSyncing(TRUE);
    $page->save();
    $this->assertStringContainsString('/node/999', Node::load($this->page->id())->get('body')->value);
    $lines = $this->import($export, TRUE);
    $this->assertSame('Nothing to change.', end($lines));
  }

  /**
   * A revision made only on the target stops the import.
   */
  public function testConflict(): void {
    $this->editLocally();
    $export = $this->export();
    $this->revertToCopy();
    $this->maintenance();

    // Same revision id as a local one, another time: still a conflict.
    $tampered = $export;
    $tampered['entities'][0]['history'][0][1] = 999;
    $lines = $this->import($tampered, TRUE);
    $this->assertStringStartsWith('REFUSED: node ' . $this->page->uuid() . ' (Camps): changed on this site since the local copy (revision ' . $tampered['entities'][0]['history'][0][0] . ' of', current(preg_grep('/^REFUSED/', $lines)));
    $this->assertStringContainsString('Reconcile by hand, export again, and rerun.', current(preg_grep('/^REFUSED/', $lines)));
    $this->assertSame('Nothing saved.', end($lines));

    // An edit made only on the target.
    $page = Node::load($this->page->id());
    $page->setNewRevision(TRUE);
    $page->setRevisionCreationTime(3000);
    $page->setTitle('Edited on prod');
    $page->save();
    $before = $this->revisions();
    $lines = $this->import($export, TRUE);
    $this->assertStringContainsString('changed on this site since the local copy', current(preg_grep('/^REFUSED/', $lines)));
    $this->assertSame($before, $this->revisions());
    $this->assertSame('Edited on prod', Node::load($this->page->id())->label());

    // Made by a script on the target: no conflict check.
    $export['entities'][0]['created_by_script'] = TRUE;
    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 1 entities.', end($lines));
  }

  /**
   * The manifest can accept 1 known target revision: the local copy then
   * replaces it, and any other target revision is still a conflict.
   */
  public function testAcceptTargetRevision(): void {
    $this->editLocally();
    $export = $this->export();
    $this->revertToCopy();
    $this->maintenance();
    $name = 'node ' . $this->page->uuid() . ' (Camps)';

    // Not needed while the target is at a local revision.
    $spare = $export;
    $spare['entities'][0]['accept_target_revision'] = [9999, 3000];
    $this->assertContains("$name: accept_target_revision isn't needed: this site is at a local revision.", $this->import($spare));

    // The known edit on the target, as on prod.
    $page = Node::load($this->page->id());
    $page->setNewRevision(TRUE);
    $page->setRevisionCreationTime(3000);
    $page->setTitle('Edited on prod');
    $page->save();
    $rev = (int) $page->getRevisionId();

    // Another time on the same revision id is still a conflict.
    $wrong = $export;
    $wrong['entities'][0]['accept_target_revision'] = [$rev, 3001];
    $refusal = current(preg_grep('/^REFUSED/', $this->import($wrong)));
    $this->assertStringContainsString('changed on this site since the local copy', $refusal);
    $this->assertStringContainsString(sprintf('The manifest accepts revision %d of %s, not this one.', $rev, date('Y-m-d H:i:s', 3001)), $refusal);

    $export['entities'][0]['accept_target_revision'] = [$rev, 3000];
    $lines = $this->import($export);
    $this->assertEmpty(preg_grep('/^REFUSED/', $lines), implode("\n", $lines));
    $this->assertContains(sprintf('%s: the local copy replaces revision %d of %s here, which the manifest accepts.', $name, $rev, date('Y-m-d H:i:s', 3000)), $lines);
    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 1 entities.', end($lines), implode("\n", $lines));
    $this->assertSame('Camps', Node::load($this->page->id())->label());
    $lines = $this->import($export);
    $this->assertSame('Nothing to change.', end($lines));

    // A later edit on the target is a conflict again.
    $page = Node::load($this->page->id());
    $page->setNewRevision(TRUE);
    $page->setRevisionCreationTime(4000);
    $page->setTitle('Edited again');
    $page->save();
    $this->assertStringContainsString('changed on this site since the local copy', current(preg_grep('/^REFUSED/', $this->import($export))));
  }

  /**
   * The manifest's accept_target_revision is checked by the export.
   */
  public function testAcceptTargetRevisionManifest(): void {
    $this->editLocally();
    $entry = fn(string $accept) => '      accept_target_revision: ' . $accept . "\n";
    $record = $this->export($entry("{rev: 9999, time: '1970-01-01T00:50:00+00:00'}"))['entities'][0];
    $this->assertSame([9999, 3000], $record['accept_target_revision']);
    // Unquoted, the YAML gives a timestamp.
    $this->assertSame([9999, 3000], $this->export($entry('{rev: 9999, time: 1970-01-01T00:50:00+00:00}'))['entities'][0]['accept_target_revision']);

    $name = 'node ' . $this->page->uuid();
    $refused = function (string $accept, string $message) use ($entry): void {
      try {
        $this->export($entry($accept));
        $this->fail("No refusal for $accept.");
      }
      catch (\RuntimeException $e) {
        $this->assertSame($message, $e->getMessage());
      }
    };
    $refused("{rev: 9999, time: '1970-01-01 00:50'}", "$name: accept_target_revision time \"1970-01-01 00:50\" isn't an ISO time with its offset, for example 2026-12-16T20:14:43-05:00.");
    $refused('{time: 3000}', "$name: accept_target_revision needs rev (a revision id) and time, for example {rev: 399, time: '2026-12-16T20:14:43-05:00'}.");
    [$rev, $time] = $this->container->get('picc_ext.content_codec')->revisionStamp($this->page);
    $refused("{rev: $rev, time: $time}", "$name: revision $rev is a local revision, so it needs no accept_target_revision.");
  }

  /**
   * New entities belong to --owner, whose name is never written out.
   */
  public function testCreateAndOwner(): void {
    $this->editLocally();
    $block = BlockContent::create(['type' => 'basic', 'info' => 'Thanks', 'body' => ['value' => '<p>Thanks</p>', 'format' => 'plain_text']]);
    $block->save();
    $export = $this->export("  block_content:\n    - uuid: " . $block->uuid() . "\n");
    $json = Json::encode($export);
    $page_uuid = $this->page->uuid();
    $this->page->delete();
    $block->delete();

    $this->maintenance();
    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 2 entities.', end($lines));
    $owner = (int) user_load_by_name(static::OWNER)->id();
    $page = $this->container->get('entity.repository')->loadEntityByUuid('node', $page_uuid);
    $this->assertSame($owner, (int) $page->getOwnerId());
    $this->assertSame($owner, (int) $page->getRevisionUserId());
    $this->assertSame('entity:node/' . $this->target->id(), $page->get('field_banner_primary')->uri);
    $this->assertSame('Camps FR', $page->getTranslation('fr')->label());
    $this->assertSame($owner, (int) $page->getTranslation('fr')->getOwnerId());
    $this->assertSame('Thanks', $this->container->get('entity.repository')->loadEntityByUuid('block_content', $block->uuid())->label());

    foreach ([implode("\n", $lines), $json, $page->getRevisionLogMessage()] as $output) {
      $this->assertStringNotContainsString(static::OWNER, $output);
    }
    // An owner that doesn't exist stops --apply.
    $page->delete();
    $lines = $this->container->get('picc_ext.content_importer')->run($export, TRUE, 'nobody');
    $this->assertSame('REFUSED: --owner must name an existing account.', $lines[count($lines) - 2]);
    $this->assertContains('The --owner account isn\'t on this site.', $lines);
  }

  /**
   * Products: a field diff, never created, variations never saved.
   */
  public function testProducts(): void {
    $variation = ProductVariation::create(['type' => 'default', 'sku' => 'A1', 'price' => ['number' => '10', 'currency_code' => 'USD']]);
    $variation->save();
    $product = Product::create(['type' => 'default', 'title' => 'Mini Canoe', 'stores' => [$this->store], 'variations' => [$variation], 'field_location' => 'Beach']);
    $product->save();
    $product->set('field_location', 'Dock')->save();
    $export = $this->export("  commerce_product:\n    - uuid: " . $product->uuid() . "\n");
    $this->assertNull($export['entities'][1]['history']);
    $product->set('field_location', 'Beach')->save();
    $this->revertToCopy();

    $this->maintenance();
    $counts = $this->counts();
    picc_ext_deploy_test_writes(TRUE);
    $lines = $this->import($export, TRUE);
    $this->assertContains('commerce_product ' . $product->uuid() . ' (Mini Canoe): update en field_location: "[{"value":"Beach"}]" -> "[{"value":"Dock"}]"', $lines);
    $this->assertSame('Saved 1 entities.', end($lines));
    $this->assertSame('Dock', Product::load($product->id())->get('field_location')->value);
    $this->assertSame(['save commerce_product'], array_values(array_unique(picc_ext_deploy_test_writes())));
    $this->assertSame($counts, $this->counts());

    // A product missing on the target is never created.
    $product->delete();
    $product_count = $this->counts()['commerce_product'];
    $lines = $this->import($export, TRUE);
    $this->assertContains('REFUSED: commerce_product ' . $export['entities'][1]['uuid'] . " (Mini Canoe) isn't on this site. Run the product scripts first.", $lines);
    $this->assertSame($product_count, $this->counts()['commerce_product']);
  }

  /**
   * Types outside the allow-list, and missing references, stop it all.
   */
  public function testRefusals(): void {
    $this->editLocally();
    $export = $this->export();
    $this->revertToCopy();
    $this->maintenance();
    $before = $this->revisions();

    $bad = $export;
    $bad['entities'][] = ['type' => 'user', 'uuid' => 'x', 'langcode' => 'en', 'translations' => ['en' => ['label' => 'Admin']]];
    $lines = $this->import($bad, TRUE);
    $this->assertContains('REFUSED: user x (Admin): this import never writes user.', $lines);
    // The owner check shows even when something is refused.
    $this->assertContains('The --owner account is uid ' . user_load_by_name(static::OWNER)->id() . '.', $lines);

    $this->target->delete();
    $lines = $this->import($export, TRUE);
    $this->assertContains('REFUSED: The content refers to node ' . $export['required'][0][1] . ', which is neither in the export nor on this site.', $lines);
    $this->assertSame($before, $this->revisions());

    // The manifest can't name a type or a computed field the export
    // doesn't carry.
    $this->expectExceptionMessage("The manifest section \"user\" isn't a type this export carries.");
    $this->container->get('picc_ext.content_exporter')->build("entities:\n  user:\n    - uuid: x\n");
  }

  /**
   * The plan validates as the owner: a stale heading link is refused.
   */
  public function testValidation(): void {
    $this->page->setNewRevision(TRUE);
    $this->page->setRevisionCreationTime(2000);
    $this->page->set('body', ['value' => '<h2>Our camps</h2>', 'format' => 'plain_text']);
    $this->page->set('field_banner', TRUE);
    $this->page->set('field_banner_primary', ['uri' => 'internal:#gone', 'title' => 'Go']);
    $this->page->save();
    $manifest = "fields:\n  node.page: [body, field_banner, field_banner_primary]\nentities:\n  node:\n    - uuid: " . $this->page->uuid() . "\n";
    $export = $this->container->get('picc_ext.content_exporter')->build($manifest);
    $this->revertToCopy();
    $this->maintenance();
    $before = $this->revisions();

    $lines = $this->import($export, TRUE);
    $refusals = preg_grep('/^REFUSED: node .* \(Camps\): en field_banner_primary: .*#gone/', $lines);
    $this->assertCount(1, $refusals, implode("\n", $lines));
    $this->assertSame('Nothing saved.', end($lines));
    $this->assertSame($before, $this->revisions());

    // Without --owner the dry run can't validate, and says so first.
    $lines = $this->container->get('picc_ext.content_importer')->run($export);
    $this->assertSame('No --owner: validation skipped.', $lines[0]);
    $this->assertEmpty(preg_grep('/^REFUSED/', $lines));

    // The matching heading makes it valid.
    $export['entities'][0]['translations']['en']['fields']['body'][0]['value'] = '<h2>Gone</h2>';
    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 1 entities.', end($lines), implode("\n", $lines));
  }

  /**
   * The export goes outside the repo, or in an ignored folder outside html/.
   */
  public function testExportFolder(): void {
    $exporter = $this->container->get('picc_ext.content_exporter');
    $file_system = $this->container->get('file_system');
    $repo = dirname($this->root);
    foreach (["$repo/documentation/export-test", "$repo/html/export-test", "$repo/deploy-exports/../documentation/x"] as $out) {
      try {
        $exporter->write(['entities' => []], $out);
        $this->fail("$out was allowed.");
      }
      catch (\RuntimeException) {
        $this->assertDirectoryDoesNotExist($out);
      }
    }
    $out = "$repo/deploy-exports/kernel-test-" . getmypid();
    $this->assertSame("$out/content.json", $exporter->write(['entities' => []], $out));
    $file_system->deleteRecursive($out);
    $out = $file_system->getTempDirectory() . '/export-test-' . getmypid();
    $this->assertFileExists($exporter->write(['entities' => []], $out));
    $file_system->deleteRecursive($out);
  }

  /**
   * Row counts of the tables the import must never change.
   */
  protected function counts(): array {
    $database = $this->container->get('database');
    $counts = [];
    $tables = [
      'users_field_data' => 'users',
      'profile' => 'profiles',
      'commerce_order' => 'orders',
      'commerce_order_item' => 'order items',
      'commerce_product_variation_field_data' => 'variations',
      'commerce_product' => 'commerce_product',
      'commerce_store_field_data' => 'stores',
      'commerce_stock_location' => 'stock locations',
      'commerce_stock_transaction' => 'stock transactions',
      'commerce_stock_location_level' => 'stock levels',
    ];
    foreach ($tables as $table => $name) {
      $counts[$name] = (int) $database->select($table)->countQuery()->execute()->fetchField();
    }
    return $counts;
  }

}
