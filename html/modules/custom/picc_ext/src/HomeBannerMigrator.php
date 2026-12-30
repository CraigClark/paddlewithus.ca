<?php

namespace Drupal\picc_ext;

use Drupal\block_content\BlockContentInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;

/**
 * Moves the home page hero (a basic block) into a Banner block.
 *
 * One-off content move for refresh H15 M2. A block can't change its type,
 * so this:
 * - reads the hero section from the body of the block the home hero
 *   placement shows, in each translation (with BannerMigrator::readHero),
 * - creates a Banner block with a fixed UUID, so the placement config can
 *   name it on every site,
 * - points the placement at the new block,
 * - sends the old block to the Trash (a soft delete).
 * It refuses when the hero holds content no field takes.
 */
class HomeBannerMigrator {

  /**
   * The new Banner block's UUID. block.block.daisyui_ext_home_hero names it.
   */
  public const UUID = '857d617e-d7f0-41b9-b726-ef4bf311006e';

  /**
   * The home hero block placement.
   */
  public const PLACEMENT = 'daisyui_ext_home_hero';

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly EntityRepositoryInterface $entityRepository,
    protected readonly LanguageManagerInterface $languageManager,
    protected readonly BannerMigrator $bannerMigrator,
    protected readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Plans, and with $apply saves, the move.
   *
   * @param bool $apply
   *   FALSE (the default) only reports.
   *
   * @return string[]
   *   Report lines.
   */
  public function run(bool $apply = FALSE): array {
    $placement = $this->entityTypeManager->getStorage('block')->load(self::PLACEMENT);
    if (!$placement) {
      return ['No ' . self::PLACEMENT . ' block placement. Nothing to move.'];
    }
    $existing = $this->entityRepository->loadEntityByUuid('block_content', self::UUID);
    [$provider, $uuid] = explode(':', (string) $placement->getPluginId(), 2) + [1 => ''];
    if ($existing && $uuid === self::UUID) {
      return ['Already moved: the placement shows Banner block ' . $existing->id() . '.'];
    }
    if ($existing) {
      return ['Banner block ' . self::UUID . ' already exists (' . $existing->id() . '), but the placement shows ' . $placement->getPluginId() . '. Check by hand.'];
    }
    $source = $provider === 'block_content' ? $this->entityRepository->loadEntityByUuid('block_content', $uuid) : NULL;
    if (!$source instanceof BlockContentInterface || !$source->hasField('body')) {
      return ['The placement shows ' . $placement->getPluginId() . ', which is not a custom block with a body. Nothing to move.'];
    }

    $lines = [];
    $plans = [];
    $refused = FALSE;
    foreach (array_keys($source->getTranslationLanguages()) as $langcode) {
      $translation = $source->getTranslation($langcode);
      $read = $this->bannerMigrator->readHero((string) $translation->get('body')->value, TRUE);
      $prefix = 'Block ' . $source->id() . " $langcode";
      if ($read === NULL) {
        $lines[] = "$prefix: no hero section in the body.";
        $refused = TRUE;
        continue;
      }
      $plans[$langcode] = $read;
      $lines[] = "$prefix: photo: " . ($read['image'] ?: 'NOT FOUND');
      $lines[] = "$prefix: line above the title: " . ($read['eyebrow'] !== '' ? $read['eyebrow'] : '(none)');
      $lines[] = "$prefix: title: " . ($read['h1'] !== '' ? $read['h1'] : 'NOT FOUND');
      $lines[] = "$prefix: text: " . ($read['text'] !== '' ? $read['text'] : '(none)');
      foreach ($read['buttons'] as $i => [$link, $title]) {
        $lines[] = "$prefix: " . ($i === 0 ? 'primary' : ($i === 1 ? 'secondary' : 'EXTRA, NOT MOVED')) . " button: $title -> $link";
      }
      if (trim(strip_tags($read['body'])) !== '') {
        $read['unexpected'][] = 'content outside the hero section';
      }
      if (!$read['image'] || $read['h1'] === '') {
        $read['unexpected'][] = 'no photo or no title';
      }
      if ($read['unexpected']) {
        $lines[] = "$prefix: not moved: unexpected content: " . implode(', ', $read['unexpected']);
        $refused = TRUE;
      }
    }
    foreach (array_keys($this->languageManager->getLanguages()) as $langcode) {
      if (!isset($plans[$langcode]) && !$source->hasTranslation($langcode)) {
        $lines[] = 'Block ' . $source->id() . " $langcode: no translation. Add it on the new Banner block after the move.";
      }
    }
    if ($refused) {
      $lines[] = 'Nothing moved. Fix the hero by hand first.';
      return $lines;
    }
    if (!$apply) {
      $lines[] = 'Dry run: nothing saved. Run again with --apply to save.';
      return $lines;
    }

    $default = $source->getUntranslated()->language()->getId();
    $storage = $this->entityTypeManager->getStorage('block_content');
    $banner = $storage->create([
      'type' => 'banner',
      'uuid' => self::UUID,
      'langcode' => $default,
      'info' => $source->getUntranslated()->label(),
      'reusable' => TRUE,
      'field_banner_image' => $plans[$default]['image'],
    ] + $this->values($plans[$default]));
    foreach ($plans as $langcode => $read) {
      if ($langcode !== $default) {
        $banner->addTranslation($langcode, ['info' => $source->getTranslation($langcode)->label()] + $this->values($read));
      }
    }
    $banner->setRevisionLogMessage('Moved the home hero into a Banner block (refresh H15).');
    $banner->save();
    $lines[] = 'Created Banner block ' . $banner->id() . ' (' . self::UUID . ').';

    // Change the plugin in the raw config: a loaded block keeps its old
    // plugin instance. Then load and save it, so Drupal recalculates the
    // dependencies (the new block's content dependency).
    $plugin = 'block_content:' . self::UUID;
    $this->configFactory->getEditable('block.block.' . self::PLACEMENT)
      ->set('plugin', $plugin)
      ->set('settings.id', $plugin)
      ->save();
    $blocks = $this->entityTypeManager->getStorage('block');
    $blocks->resetCache([self::PLACEMENT]);
    $blocks->load(self::PLACEMENT)->save();
    $lines[] = 'Placement ' . self::PLACEMENT . ' now shows the Banner block.';

    // The Trash module makes this a soft delete.
    $source->delete();
    $lines[] = 'Block ' . $source->id() . ' sent to the Trash.';
    return $lines;
  }

  /**
   * The translatable field values for one translation.
   */
  protected function values(array $read): array {
    $values = [
      'field_banner_eyebrow' => $read['eyebrow'],
      'field_banner_title' => $read['h1'],
      'field_banner_text' => $read['text'],
    ];
    foreach (['field_banner_primary', 'field_banner_secondary'] as $i => $field) {
      $button = $read['buttons'][$i] ?? NULL;
      $values[$field] = $button ? ['uri' => $button[0], 'title' => $button[1]] : [];
    }
    return $values;
  }

}
