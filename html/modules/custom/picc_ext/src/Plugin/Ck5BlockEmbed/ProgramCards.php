<?php

namespace Drupal\picc_ext\Plugin\Ck5BlockEmbed;

use Drupal\ck5_block_embed\Plugin\Ck5BlockEmbed\ViewBlock;
use Drupal\Core\Form\FormStateInterface;

/**
 * The Embed Block button's view blocks, limited to the program cards.
 *
 * Replaces ck5_block_embed's view_block plugin class through
 * picc_ext_ck5_block_embed_info_alter(), so the plugin ID and the stored
 * tag stay the same (<ck5-block-embed data-plugin-id="view_block">).
 * Editors pick from the programs view's card blocks by a plain name, not
 * from every view block on the site.
 */
class ProgramCards extends ViewBlock {

  /**
   * The programs view's card blocks editors can embed, by display ID.
   *
   * @return array
   *   Plain names keyed by display ID, in list order.
   */
  public static function displays(): array {
    return [
      'block_camps' => t('Summer camps'),
      'block_sprint' => t('Sprint programs (not adult sprint)'),
      'block_adults' => t('Programs for adults'),
      'block_sale' => t('Programs with a sale price'),
      'block_card' => t('All programs, grouped by type'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildConfigurationForm($form, $form_state);
    // The same option values as view_block: JSON with the view and display.
    $options = [];
    foreach (static::displays() as $display_id => $label) {
      $options[json_encode(['view_id' => 'programs', 'display_id' => $display_id])] = $label;
    }
    $form['block_id']['#title'] = t('Program cards');
    $form['block_id']['#description'] = t('Pick which programs to show as cards. To change them later, select the cards and click this button again.');
    $form['block_id']['#options'] = $options;
    $saved = $this->configuration['block_id'];
    $form['block_id']['#default_value'] = isset($options[$saved]) ? $saved : array_key_first($options);
    unset($form['block_id']['#empty_option']);
    return $form;
  }

}
