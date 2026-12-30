<?php

namespace Drupal\picc_ext\Plugin\CKEditor5Plugin;

use Drupal\ck5_block_embed\Plugin\CKEditor5Plugin\Ck5BlockEmbed;
use Drupal\editor\EditorInterface;

/**
 * The editor's Embed Block button, with plain words for volunteers.
 *
 * Replaces the module's plugin class through
 * picc_ext_ckeditor5_plugin_info_alter(). The module hard-codes "Embed
 * Block" as the toolbar tooltip and the dialog title.
 */
class BlockEmbedButton extends Ck5BlockEmbed {

  /**
   * The button's label, also the dialog title.
   */
  public static function label(): string {
    // Neutral on purpose: step 4 puts custom blocks behind the same button.
    return (string) t('Insert cards or block');
  }

  /**
   * {@inheritdoc}
   */
  public function getDynamicPluginConfig(array $static_plugin_config, EditorInterface $editor): array {
    $config = parent::getDynamicPluginConfig($static_plugin_config, $editor);
    if (isset($config['ck5BlockEmbed']['buttons']['default'])) {
      $config['ck5BlockEmbed']['buttons']['default']['label'] = static::label();
    }
    return $config;
  }

  /**
   * {@inheritdoc}
   */
  public function getDialogSettings(): array {
    return ['title' => static::label()] + parent::getDialogSettings();
  }

}
