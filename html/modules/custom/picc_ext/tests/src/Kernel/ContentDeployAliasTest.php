<?php

namespace Drupal\Tests\picc_ext\Kernel;

use Drupal\commerce_product\Entity\Product;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\pathauto\Entity\PathautoPattern;
use Drupal\pathauto\PathautoState;
use Drupal\redirect\Entity\Redirect;
use Drupal\system\Entity\Menu;
use Drupal\Tests\commerce\Kernel\CommerceKernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests aliases, redirects and menu links in the content deploy (H16 set 3).
 *
 * 1 database plays both sides: the export is taken from the local state,
 * then the rows are changed to what prod holds. The fixtures copy the prod
 * shapes the manifest names: node 137 (the old alias is the only row) and
 * product 8 (the old alias is newer than the one that stays). Trash is on
 * for aliases, as on the site.
 */
#[Group('picc_ext')]
#[RunTestsInSeparateProcesses]
class ContentDeployAliasTest extends CommerceKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node', 'field', 'text', 'filter', 'link', 'language', 'content_translation',
    'path', 'path_alias', 'token', 'pathauto', 'redirect', 'menu_link_content',
    'trash', 'commerce_product', 'picc_ext', 'picc_ext_deploy_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * The page whose French alias moved (node 137's shape).
   */
  protected NodeInterface $page;

  /**
   * A page that links point at.
   */
  protected NodeInterface $other;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installEntitySchema('menu_link_content');
    $this->installEntitySchema('commerce_product');
    $this->installEntitySchema('commerce_product_variation');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'language', 'pathauto', 'redirect', 'trash', 'commerce_product']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->config('trash.settings')->set('enabled_entity_types', ['path_alias' => []])->save();
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
    User::create(['name' => 'owner'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    Menu::create(['id' => 'main', 'label' => 'Main'])->save();

    $this->other = Node::create(['type' => 'page', 'title' => 'Sprint', 'path' => ['pathauto' => PathautoState::SKIP]]);
    $this->other->save();
    $this->page = Node::create(['type' => 'page', 'title' => 'Regattas', 'path' => ['pathauto' => PathautoState::SKIP]]);
    $this->page->addTranslation('fr', ['title' => 'Régates', 'path' => ['pathauto' => PathautoState::SKIP]]);
    $this->page->save();
  }

  /**
   * Adds an alias row.
   */
  protected function alias(string $path, string $alias, string $langcode, ?string $uuid = NULL): PathAlias {
    $row = PathAlias::create(['path' => $path, 'alias' => $alias, 'langcode' => $langcode] + ($uuid ? ['uuid' => $uuid] : []));
    $row->save();
    return $row;
  }

  /**
   * Deletes for good, past the Trash, as a row that never existed.
   */
  protected function purge(object $entity): void {
    $this->container->get('trash.manager')->executeInTrashContext('ignore', fn() => $entity->delete());
  }

  /**
   * Builds an export from a manifest's entities.
   */
  protected function export(string $entities, string $page_fields = 'path'): array {
    $yaml = "fields:\n  node.page: [$page_fields]\n  commerce_product.default: [path]\n  menu_link_content: [title, link, parent, weight, enabled, menu_name]\nentities:\n" . $entities;
    return $this->container->get('picc_ext.content_exporter')->build($yaml);
  }

  /**
   * Runs the import as the owner.
   */
  protected function import(array $export, bool $apply = FALSE): array {
    if ($apply) {
      $this->container->get('state')->set('system.maintenance_mode', TRUE);
    }
    return $this->container->get('picc_ext.content_importer')->run($export, $apply, 'owner');
  }

  /**
   * Asserts a dry run has nothing to change.
   */
  protected function assertNothing(array $export): void {
    $lines = $this->import($export);
    $this->assertSame('Nothing to change.', end($lines), implode("\n", $lines));
  }

  /**
   * Returns a page's path.
   */
  protected function path(NodeInterface $node): string {
    return '/node/' . $node->id();
  }

  /**
   * Node 137's shape. Locally the French alias is a new row, and the old row
   * is gone. On prod the old row is the only French alias, and a redirect
   * from the new alias is there too.
   */
  public function testReplacedOnlyRow(): void {
    $page = $this->path($this->page);
    $this->alias($page, '/regattas', 'en');
    $new = $this->alias($page, '/regates-et-resultats', 'fr');
    $redirect = Redirect::create();
    $redirect->setSource('regates-2026');
    $redirect->setRedirect($page);
    $redirect->setLanguage('fr');
    $redirect->setStatusCode(301);
    $redirect->save();
    $old_uuid = '91a36c9e-6053-4fef-9c7e-abc5a5af7c88';
    $export = $this->export("  node:\n    - uuid: {$this->page->uuid()}\n  redirect:\n    - uuid: {$redirect->uuid()}\n  replaced_aliases:\n    - uuid: $old_uuid\n      path: $page\n      alias: /regates-2026\n      langcode: fr\n");
    $this->assertSame([['uuid' => $new->uuid(), 'alias' => '/regates-et-resultats']], $export['entities'][0]['translations']['fr']['aliases']);
    $this->assertSame(['node', $this->page->uuid()], $export['replaced_aliases'][0]['entity']);
    $this->assertNothing($export);

    // Prod: the old alias is the only French row, there's no redirect from
    // it, and a redirect from the new alias goes elsewhere.
    $this->purge($new);
    $redirect->delete();
    $this->alias($page, '/regates-2026', 'fr', $old_uuid);
    $stale = Redirect::create();
    $stale->setSource('regates-et-resultats');
    $stale->setRedirect($this->path($this->other));
    $stale->setLanguage('fr');
    $stale->setStatusCode(301);
    $stale->save();

    $lines = $this->import($export);
    $name = "node {$this->page->uuid()} (Regattas)";
    $this->assertContains("$name: delete alias /regates-2026 (fr) for $page, replaced by /regates-et-resultats.", $lines);
    $this->assertContains("$name: create alias /regates-et-resultats (fr).", $lines);
    $this->assertContains('Delete redirect /regates-et-resultats (fr) -> internal:' . $this->path($this->other) . ' (' . $stale->uuid() . '): the new alias replaces it.', $lines);
    $this->assertContains("redirect {$redirect->uuid()} (/regates-2026): create, /regates-2026 (fr).", $lines);
    $this->assertContains('2 alias writes.', $lines);

    // Without the replaced alias, the old row is refused: it would shadow
    // the redirect.
    $unlisted = $export;
    $unlisted['replaced_aliases'] = [];
    $refused = $this->import($unlisted);
    $this->assertContains("REFUSED: $name: the alias /regates-2026 (fr) here isn't in the export. List it in replaced_aliases, or remove it by hand.", $refused, implode("\n", $refused));

    picc_ext_deploy_test_writes(TRUE);
    picc_ext_deploy_test_deleted(TRUE);
    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 1 entities and 2 alias writes.', end($lines), implode("\n", $lines));
    // The only hard delete is the predicted redirect. The replaced alias
    // goes to the Trash, which is a save.
    $this->assertSame(['redirect' => [$stale->uuid()]], picc_ext_deploy_test_deleted());
    $writes = array_values(array_unique(picc_ext_deploy_test_writes()));
    $this->assertEmpty(array_diff($writes, ['save path_alias', 'delete path_alias', 'delete redirect', 'save redirect']), implode(', ', $writes));
    $this->assertNotContains('save node', $writes);

    // The old alias is in the Trash, so it no longer resolves, and the
    // redirect fires from it.
    $repository = $this->container->get('path_alias.repository');
    $this->assertNull($repository->lookupByAlias('/regates-2026', 'fr'));
    $this->assertNotEmpty($this->container->get('trash.manager')->executeInTrashContext('inactive', fn() => $this->container->get('entity_type.manager')->getStorage('path_alias')->getQuery()->accessCheck(FALSE)->condition('uuid', $old_uuid)->execute()));
    $found = $repository->lookupBySystemPath($page, 'fr');
    $this->assertSame('/regates-et-resultats', $found['alias']);
    $this->assertSame($new->uuid(), PathAlias::load($found['id'])->uuid());
    $match = $this->container->get('redirect.repository')->findMatchingRedirect('regates-2026', [], 'fr');
    $this->assertSame('internal:' . $page, $match->get('redirect_redirect')->uri);
    $this->assertNull(Redirect::load($stale->id()));

    $this->assertNothing($export);
  }

  /**
   * Product 8's shape: on prod the old alias is newer than the one that
   * stays, so it's the one the page shows.
   */
  public function testReplacedNewerRow(): void {
    $page = $this->path($this->page);
    $kept = $this->alias($page, '/canoe-kids', 'fr');
    $old_uuid = 'eef440e4-1661-475d-a31a-842924693547';
    $manifest = "  node:\n    - uuid: {$this->page->uuid()}\n";
    $replaced = "  replaced_aliases:\n    - uuid: $old_uuid\n      path: $page\n      alias: /jeunes-en-canot\n      langcode: fr\n";
    $export = $this->export($manifest . $replaced);
    $plain = $this->export($manifest);
    $this->alias($page, '/jeunes-en-canot', 'fr', $old_uuid);
    $this->assertSame('/jeunes-en-canot', $this->container->get('path_alias.repository')->lookupBySystemPath($page, 'fr')['alias']);

    $name = "node {$this->page->uuid()} (Regattas)";
    $refused = $this->import($plain);
    $this->assertContains("REFUSED: $name: the alias /jeunes-en-canot (fr) here isn't in the export. List it in replaced_aliases, or remove it by hand.", $refused, implode("\n", $refused));

    $lines = $this->import($export, TRUE);
    $this->assertContains("$name: delete alias /jeunes-en-canot (fr) for $page, replaced by /canoe-kids.", $lines);
    $this->assertSame('Saved 0 entities and 1 alias writes.', end($lines), implode("\n", $lines));
    $found = $this->container->get('path_alias.repository')->lookupBySystemPath($page, 'fr');
    $this->assertSame($kept->id(), $found['id']);
    $this->assertSame($kept->uuid(), PathAlias::load($found['id'])->uuid());
    $this->assertNothing($export);
  }

  /**
   * The 2nd pass saves a page again after its alias writes: a link to a page
   * this run creates. The save must see the aliases as they are now.
   */
  public function testDeferredAfterAliasWrite(): void {
    FieldStorageConfig::create(['field_name' => 'field_banner_primary', 'entity_type' => 'node', 'type' => 'link'])->save();
    FieldConfig::create(['field_name' => 'field_banner_primary', 'entity_type' => 'node', 'bundle' => 'page', 'translatable' => TRUE])->save();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->page = Node::load($this->page->id());
    $camps = Node::create(['type' => 'page', 'title' => 'Camps', 'path' => ['pathauto' => PathautoState::SKIP]]);
    $camps->save();
    $camps_alias = $this->alias($this->path($camps), '/camps', 'en');
    $page = $this->path($this->page);
    $this->alias($page, '/regattas', 'en');
    $new = $this->alias($page, '/regates-et-resultats', 'fr');
    $this->page->set('field_banner_primary', ['uri' => 'entity:node/' . $camps->id()]);
    $this->page->getTranslation('fr')->set('field_banner_primary', ['uri' => 'entity:node/' . $camps->id()]);
    $this->page->save();
    $old_uuid = '91a36c9e-6053-4fef-9c7e-abc5a5af7c88';
    // The page first, so its link waits for the 2nd pass.
    $export = $this->export("  node:\n    - uuid: {$this->page->uuid()}\n    - uuid: {$camps->uuid()}\n  replaced_aliases:\n    - uuid: $old_uuid\n      path: $page\n      alias: /regates-2026\n      langcode: fr\n", 'path, field_banner_primary');

    // Prod: no Camps page yet, no link, and the old French alias.
    $this->purge($camps);
    $this->assertNull(PathAlias::load($camps_alias->id()));
    $this->purge($new);
    $this->alias($page, '/regates-2026', 'fr', $old_uuid);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->page = Node::load($this->page->id());
    $this->page->set('field_banner_primary', []);
    $this->page->getTranslation('fr')->set('field_banner_primary', []);
    $this->page->setNewRevision(FALSE);
    $this->page->save();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();

    picc_ext_deploy_test_writes(TRUE);
    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 2 entities and 3 alias writes.', end($lines), implode("\n", $lines));
    // The page, Camps, then the page again for its link.
    $this->assertSame(['save node', 'save node', 'save node'], array_values(array_filter(picc_ext_deploy_test_writes(), fn($write) => $write === 'save node')));
    $created = $this->container->get('entity.repository')->loadEntityByUuid('node', $camps->uuid());
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $saved = Node::load($this->page->id());
    $this->assertSame('entity:node/' . $created->id(), $saved->getTranslation('fr')->get('field_banner_primary')->uri);
    $found = $this->container->get('path_alias.repository')->lookupBySystemPath($page, 'fr');
    $this->assertSame('/regates-et-resultats', $found['alias']);
    $this->assertNull($this->container->get('path_alias.repository')->lookupByAlias('/regates-2026', 'fr'));
    $this->assertNothing($export);
  }

  /**
   * Node 122's shape: the alias row has the same UUID on both sides, renamed
   * locally. The update frees the old text, so the export's redirect from it
   * is the one the redirect module makes.
   */
  public function testUpdateFreesOldText(): void {
    $page = $this->path($this->page);
    $row = $this->alias($page, '/code-of-conduct', 'en');
    $make = function (string $to): Redirect {
      $redirect = Redirect::create();
      $redirect->setSource('code-conduct');
      $redirect->setRedirect($to);
      $redirect->setLanguage('en');
      $redirect->setStatusCode(301);
      $redirect->save();
      return $redirect;
    };
    $redirect = $make($page);
    $export = $this->export("  node:\n    - uuid: {$this->page->uuid()}\n  redirect:\n    - uuid: {$redirect->uuid()}\n");
    $this->assertNothing($export);

    // Prod: the same row with the old text, and no redirect yet.
    $redirect->delete();
    $row->setAlias('/code-conduct')->save();
    // The rename made a redirect from /code-of-conduct, which prod doesn't
    // have.
    $redirects = $this->container->get('entity_type.manager')->getStorage('redirect');
    $redirects->delete($redirects->loadMultiple());

    $lines = $this->import($export);
    $name = "node {$this->page->uuid()} (Regattas)";
    $this->assertEmpty(preg_grep('/^REFUSED/', $lines), implode("\n", $lines));
    $this->assertContains("$name: update alias /code-conduct to /code-of-conduct (en).", $lines);
    $this->assertContains("Add redirect /code-conduct (en) -> $page: the redirect module makes it for the old alias.", $lines);
    $this->assertContains("redirect {$redirect->uuid()} (/code-conduct): the alias change makes it.", $lines);

    // To another page, the export's redirect clashes with the one made.
    $other = $export;
    foreach ($other['entities'] as &$record) {
      if ($record['type'] === 'redirect') {
        $record['redirect'] = ['uri' => 'internal:' . $this->path($this->other)];
      }
    }
    unset($record);
    $this->assertContains("REFUSED: redirect {$redirect->uuid()} (/code-conduct): the alias change makes a redirect from /code-conduct (en) to $page, and this one is different. Reconcile by hand.", $this->import($other));

    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 0 entities and 1 alias writes.', end($lines), implode("\n", $lines));
    $this->assertSame('/code-of-conduct', PathAlias::load($row->id())->getAlias());
    $this->assertSame('internal:' . $page, $this->container->get('redirect.repository')->findMatchingRedirect('code-conduct', [], 'en')->get('redirect_redirect')->uri);
    $lines = $this->import($export);
    $this->assertSame('Nothing to change.', end($lines), implode("\n", $lines));
  }

  /**
   * Product 18's shape: an entity the export doesn't carry holds the alias
   * the exported entity needs. Its replaced alias is planned and deleted
   * before the exported entity's aliases.
   */
  public function testOrphanReplacedFirst(): void {
    $page = $this->path($this->page);
    $held = $this->path($this->other);
    $old = $this->alias($held, '/sprint-2026', 'fr');
    $new = $this->alias($page, '/sprint', 'fr');
    $export = $this->export("  node:\n    - uuid: {$this->page->uuid()}\n  replaced_aliases:\n    - uuid: {$old->uuid()}\n      path: $held\n      alias: /sprint\n      langcode: fr\n");
    // Here the row was renamed in place, so a same-site run refuses it.
    $this->assertContains("REFUSED: node {$this->other->uuid()}: the replaced alias {$old->uuid()} is /sprint-2026 here, not /sprint. Reconcile by hand.", $this->import($export));

    // Prod: the held row still has the alias, and the page has none.
    $this->purge($new);
    $old->setAlias('/sprint')->save();
    $lines = $this->import($export);
    $this->assertEmpty(preg_grep('/^REFUSED/', $lines), implode("\n", $lines));
    $this->assertContains("node {$this->other->uuid()}: delete alias /sprint (fr) for $held.", $lines);
    $this->assertContains("node {$this->page->uuid()} (Regattas): create alias /sprint (fr).", $lines);

    picc_ext_deploy_test_writes(TRUE);
    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 0 entities and 2 alias writes.', end($lines), implode("\n", $lines));
    $this->assertSame($page, $this->container->get('path_alias.repository')->lookupByAlias('/sprint', 'fr')['path']);
    $this->assertNull($this->container->get('path_alias.repository')->lookupBySystemPath($held, 'fr'));
    $this->assertNotContains('save node', picc_ext_deploy_test_writes());
    $lines = $this->import($export);
    $this->assertSame('Nothing to change.', end($lines), implode("\n", $lines));
  }

  /**
   * Old aliases that still work are kept: 2 on both sides is no change.
   */
  public function testExtraAliasesKept(): void {
    $page = $this->path($this->page);
    $this->alias($page, '/regattas', 'en');
    $this->alias($page, '/regattas-and-results', 'en');
    $export = $this->export("  node:\n    - uuid: {$this->page->uuid()}\n");
    $this->assertCount(2, $export['entities'][0]['translations']['en']['aliases']);
    $this->assertNothing($export);
    $this->assertSame($page, $this->container->get('path_alias.repository')->lookupByAlias('/regattas', 'en')['path']);

    // A newest alias here that isn't the export's newest is refused.
    $this->alias($page, '/regattas', 'en');
    $name = "node {$this->page->uuid()} (Regattas)";
    $this->assertContains("REFUSED: $name: the alias /regattas (en) here isn't in the export. List it in replaced_aliases, or remove it by hand.", $this->import($export));
  }

  /**
   * A new page gets only the export's alias, with its UUID, and pathauto
   * stays off though a pattern matches.
   */
  public function testNewPage(): void {
    PathautoPattern::create(['id' => 'nodes', 'label' => 'Nodes', 'type' => 'canonical_entities:node', 'pattern' => '/auto/[node:title]'])->save();
    $page = Node::create(['type' => 'page', 'title' => 'Camps', 'path' => ['pathauto' => PathautoState::SKIP]]);
    $page->save();
    $alias = $this->alias($this->path($page), '/camps-2027', 'en');
    $export = $this->export("  node:\n    - uuid: {$page->uuid()}\n");
    $this->assertSame(0, $export['entities'][0]['pathauto']);
    $this->container->get('trash.manager')->executeInTrashContext('ignore', fn() => $page->delete());
    $this->assertNull(PathAlias::load($alias->id()));

    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 1 entities and 1 alias writes.', end($lines), implode("\n", $lines));
    $created = $this->container->get('entity.repository')->loadEntityByUuid('node', $page->uuid());
    $storage = $this->container->get('entity_type.manager')->getStorage('path_alias');
    $rows = $storage->loadMultiple($storage->getQuery()->accessCheck(FALSE)->condition('path', $this->path($created))->execute());
    $this->assertSame([$alias->uuid()], array_values(array_map(fn($row) => $row->uuid(), $rows)));
    $this->assertSame('/camps-2027', reset($rows)->getAlias());
    $this->assertSame(PathautoState::SKIP, $this->container->get('keyvalue')->get('pathauto_state.node')->get(PathautoState::getPathautoStateKey($created->id())));
    $this->assertNothing($export);

    // A page whose alias pathauto makes locally is refused.
    $export['entities'][0]['pathauto'] = PathautoState::CREATE;
    $this->assertContains("REFUSED: node {$page->uuid()} (Camps): pathauto makes its alias locally. Untick \"Generate automatic URL alias\" locally, save, and export again.", $this->import($export));
  }

  /**
   * A product the scripts made here takes the export's alias on its own row.
   */
  public function testScriptProduct(): void {
    $product = Product::create(['type' => 'default', 'title' => 'Kids', 'stores' => [$this->store], 'path' => ['pathauto' => PathautoState::SKIP]]);
    $product->save();
    $path = '/product/' . $product->id();
    $local = $this->alias($path, '/program/kids-local', 'en');
    $export = $this->export("  commerce_product:\n    - uuid: {$product->uuid()}\n      created_by_script: true\n");
    // Prod: the script made its own alias with pathauto on.
    $this->purge($local);
    // Prod loads the product fresh: drop the copy whose path field still
    // points at the local row.
    $this->container->get('entity_type.manager')->getStorage('commerce_product')->resetCache();
    $prod = $this->alias($path, '/program/kids-prod', 'en');
    $this->container->get('keyvalue')->get('pathauto_state.commerce_product')->set(PathautoState::getPathautoStateKey($product->id()), PathautoState::CREATE);

    $name = "commerce_product {$product->uuid()} (Kids)";
    $extra = $this->alias($path, '/program/kids-extra', 'en');
    $this->assertContains("REFUSED: $name: 2 aliases here in en aren't in the export (/program/kids-prod, /program/kids-extra). Remove the extra ones by hand, or list them in replaced_aliases.", $this->import($export));
    $this->purge($extra);

    $lines = $this->import($export);
    $this->assertContains("$name: update alias {$prod->uuid()} from /program/kids-prod to /program/kids-local (script-made product).", $lines);
    $this->assertContains("$name: turn pathauto off.", $lines);
    $this->assertContains("Add redirect /program/kids-prod (en) -> $path: the redirect module makes it for the old alias.", $lines);
    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 1 entities and 1 alias writes.', end($lines), implode("\n", $lines));
    $this->assertSame('/program/kids-local', PathAlias::load($prod->id())->getAlias());
    $this->assertSame(PathautoState::SKIP, $this->container->get('keyvalue')->get('pathauto_state.commerce_product')->get(PathautoState::getPathautoStateKey($product->id())));
    $this->assertSame('internal:' . $path, $this->container->get('redirect.repository')->findMatchingRedirect('program/kids-prod', [], 'en')->get('redirect_redirect')->uri);
    $this->assertNothing($export);
  }

  /**
   * Redirects: by UUID, then by source and language, and never from a live
   * alias.
   */
  public function testRedirects(): void {
    $make = function (string $source, string $to, int $status = 301): Redirect {
      $redirect = Redirect::create();
      $redirect->setSource($source);
      $redirect->setRedirect($to);
      $redirect->setLanguage('en');
      $redirect->setStatusCode($status);
      $redirect->save();
      return $redirect;
    };
    $moved = $make('moved', $this->path($this->page), 302);
    $same = $make('same', $this->path($this->page));
    $clash = $make('clash', $this->path($this->page));
    $export = $this->export("  redirect:\n    - uuid: {$moved->uuid()}\n    - uuid: {$same->uuid()}\n    - uuid: {$clash->uuid()}\n");
    $this->assertSame(['node', $this->page->uuid()], $export['required'][0]);
    // Prod: an older status, a copy prod made itself, and 1 to another page.
    $moved->setStatusCode(301);
    $moved->save();
    $same->delete();
    $twin = $make('same', $this->path($this->page));
    $clash->delete();
    $other = $make('clash', $this->path($this->other));

    $lines = $this->import($export);
    $this->assertContains("redirect {$moved->uuid()} (/moved): update status_code.", $lines);
    $this->assertContains("redirect {$same->uuid()} (/same): already here as {$twin->uuid()}.", $lines);
    $this->assertContains("REFUSED: redirect {$clash->uuid()} (/clash): a redirect from /clash (en) is already here ({$other->uuid()}), to internal:" . $this->path($this->other) . '. Reconcile by hand.', $lines);

    // A redirect from a live alias would never fire.
    $other->delete();
    $this->alias($this->path($this->other), '/clash', 'en');
    $lines = $this->import($export);
    $this->assertContains("REFUSED: redirect {$clash->uuid()} (/clash): /clash is still an alias of " . $this->path($this->other) . ' here, so the redirect would never fire. List the alias in replaced_aliases.', $lines);
  }

  /**
   * Menu links: parents first, links remapped, menus and parents checked.
   */
  public function testMenuLinks(): void {
    $parent = MenuLinkContent::create(['title' => 'About', 'menu_name' => 'main', 'link' => ['uri' => 'entity:node/' . $this->page->id()]]);
    $parent->save();
    $child = MenuLinkContent::create(['title' => 'Sprint', 'menu_name' => 'main', 'parent' => 'menu_link_content:' . $parent->uuid(), 'link' => ['uri' => 'internal:/node/' . $this->other->id()]]);
    $child->save();
    // The child first: the import sorts parents before children.
    $export = $this->export("  menu_link_content:\n    - uuid: {$child->uuid()}\n    - uuid: {$parent->uuid()}\n");
    $child->delete();
    $parent->delete();

    $lines = $this->import($export, TRUE);
    $this->assertSame('Saved 2 entities.', end($lines), implode("\n", $lines));
    $definition = $this->container->get('plugin.manager.menu.link')->getDefinition('menu_link_content:' . $child->uuid());
    $this->assertSame('menu_link_content:' . $parent->uuid(), $definition['parent']);
    $created = $this->container->get('entity.repository')->loadEntityByUuid('menu_link_content', $child->uuid());
    $this->assertSame('internal:/node/' . $this->other->id(), $created->get('link')->uri);
    $this->assertNothing($export);

    $name = "menu_link_content {$child->uuid()} (Sprint)";
    $broken = $export;
    foreach ($broken['entities'] as &$record) {
      if ($record['uuid'] === $child->uuid()) {
        $record['translations']['en']['fields']['menu_name'][0]['value'] = 'nope';
      }
    }
    $this->assertContains("REFUSED: $name: the menu nope isn't on this site.", $this->import($broken));
    foreach ($broken['entities'] as &$record) {
      if ($record['uuid'] === $child->uuid()) {
        $record['translations']['en']['fields']['menu_name'][0]['value'] = 'main';
        $record['translations']['en']['fields']['parent'][0]['value'] = 'system.nope';
      }
    }
    $this->assertContains("REFUSED: $name: its parent system.nope isn't a menu link on this site.", $this->import($broken));
  }

}
