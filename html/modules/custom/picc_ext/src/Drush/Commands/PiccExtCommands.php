<?php

namespace Drupal\picc_ext\Drush\Commands;

use Drupal\Component\Serialization\Json;
use Drupal\picc_ext\BannerMigrator;
use Drupal\picc_ext\ContentDeploy\ContentExporter;
use Drupal\picc_ext\ContentDeploy\ContentImporter;
use Drupal\picc_ext\HomeBannerMigrator;
use Drupal\picc_ext\Markup\MarkupMigrator;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for picc_ext.
 */
class PiccExtCommands extends DrushCommands {

  public function __construct(
    protected readonly BannerMigrator $bannerMigrator,
    protected readonly HomeBannerMigrator $homeBannerMigrator,
    protected readonly MarkupMigrator $markupMigrator,
    protected readonly ContentExporter $contentExporter,
    protected readonly ContentImporter $contentImporter,
  ) {
    parent::__construct();
  }

  /**
   * Moves the hand-built hero sections into the banner page title fields.
   *
   * Lists what it would do. Nothing is saved without --apply.
   */
  #[CLI\Command(name: 'picc-ext:banner-migrate')]
  #[CLI\Option(name: 'apply', description: 'Save the changes. Without it, only list them.')]
  #[CLI\Option(name: 'force', description: 'Move a hero even when it holds content no field takes. That content is lost.')]
  #[CLI\Option(name: 'nids', description: 'Comma-separated node IDs. Leave out to check every page whose body has a hero.')]
  #[CLI\Usage(name: 'drush picc-ext:banner-migrate', description: 'Dry run: list what would move.')]
  public function bannerMigrate(array $options = ['apply' => FALSE, 'force' => FALSE, 'nids' => self::REQ]): void {
    $nids = is_string($options['nids']) && $options['nids'] !== '' ? array_map('intval', explode(',', $options['nids'])) : NULL;
    foreach ($this->bannerMigrator->run($nids, (bool) $options['apply'], (bool) $options['force']) as $line) {
      $this->io()->writeln($line);
    }
  }

  /**
   * Moves the home page hero into a Banner block.
   *
   * Creates the Banner block, points the home hero placement at it and
   * sends the old block to the Trash. Lists what it would do. Nothing is
   * saved without --apply.
   */
  #[CLI\Command(name: 'picc-ext:home-banner-migrate')]
  #[CLI\Option(name: 'apply', description: 'Save the changes. Without it, only list them.')]
  #[CLI\Usage(name: 'drush picc-ext:home-banner-migrate', description: 'Dry run: list what would move.')]
  public function homeBannerMigrate(array $options = ['apply' => FALSE]): void {
    foreach ($this->homeBannerMigrator->run((bool) $options['apply']) as $line) {
      $this->io()->writeln($line);
    }
  }

  /**
   * Rewrites stored body markup for 1 refresh H15 pattern.
   *
   * Lists what it would change. Nothing is saved without --apply.
   */
  #[CLI\Command(name: 'picc-ext:migrate-markup')]
  #[CLI\Option(name: 'pattern', description: 'The pattern to convert: anchors.')]
  #[CLI\Option(name: 'apply', description: 'Save the changes. Without it, only list them.')]
  #[CLI\Usage(name: 'drush picc-ext:migrate-markup --pattern=anchors', description: 'Dry run: list the in-page links and lists that would change.')]
  public function migrateMarkup(array $options = ['pattern' => self::REQ, 'apply' => FALSE]): void {
    foreach ($this->markupMigrator->run((string) $options['pattern'], (bool) $options['apply']) as $line) {
      $this->io()->writeln($line);
    }
  }

  /**
   * Writes the refresh content in a manifest to an export folder (H16).
   *
   * Run locally. The folder must be outside the repo.
   */
  #[CLI\Command(name: 'picc-ext:content-export')]
  #[CLI\Option(name: 'manifest', description: 'The manifest YAML file.')]
  #[CLI\Option(name: 'out', description: 'The export folder, outside the repo.')]
  #[CLI\Usage(name: 'drush picc-ext:content-export --manifest=/path/manifest.yml --out=/path/export', description: 'Write content.json to the folder.')]
  public function contentExport(array $options = ['manifest' => self::REQ, 'out' => self::REQ]): int {
    if (!is_string($options['manifest']) || !is_readable($options['manifest']) || !is_string($options['out'])) {
      $this->io()->error('Give --manifest (a readable file) and --out.');
      return self::EXIT_FAILURE;
    }
    try {
      $export = $this->contentExporter->build(file_get_contents($options['manifest']));
      $path = $this->contentExporter->write($export, $options['out']);
    }
    catch (\RuntimeException $e) {
      $this->io()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    foreach ($export['report'] as $line) {
      $this->io()->writeln($line);
    }
    $this->io()->writeln(sprintf('Wrote %d entities and %d references to %s.', count($export['entities']), count($export['required']), $path));
    return self::EXIT_SUCCESS;
  }

  /**
   * Brings an export into this site (H16). Run once on each target.
   *
   * Lists what it would change. Nothing is saved without --apply, and
   * --apply needs maintenance mode.
   */
  #[CLI\Command(name: 'picc-ext:content-import')]
  #[CLI\Option(name: 'file', description: 'The export\'s content.json.')]
  #[CLI\Option(name: 'owner', description: 'The account that owns new content. Needed with --apply.')]
  #[CLI\Option(name: 'apply', description: 'Save the changes. Without it, only list them.')]
  #[CLI\Usage(name: 'drush picc-ext:content-import --file=/path/export/content.json', description: 'Dry run: list what would change.')]
  public function contentImport(array $options = ['file' => self::REQ, 'owner' => self::REQ, 'apply' => FALSE]): int {
    if (!is_string($options['file']) || !is_readable($options['file'])) {
      $this->io()->error('Give --file, the export\'s content.json.');
      return self::EXIT_FAILURE;
    }
    $export = Json::decode(file_get_contents($options['file']));
    if (!is_array($export) || ($export['version'] ?? NULL) !== 1) {
      $this->io()->error('That file isn\'t a content export.');
      return self::EXIT_FAILURE;
    }
    $lines = $this->contentImporter->run($export, (bool) $options['apply'], is_string($options['owner']) ? $options['owner'] : NULL, dirname(realpath($options['file'])));
    foreach ($lines as $line) {
      $this->io()->writeln($line);
    }
    return str_starts_with((string) end($lines), 'Nothing saved.') && preg_grep('/^(REFUSED|FAILED)/', $lines) ? self::EXIT_FAILURE : self::EXIT_SUCCESS;
  }

}
