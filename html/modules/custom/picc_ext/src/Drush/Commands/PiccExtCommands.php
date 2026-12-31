<?php

namespace Drupal\picc_ext\Drush\Commands;

use Drupal\picc_ext\BannerMigrator;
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

}
