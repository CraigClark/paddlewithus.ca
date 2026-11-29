<?php

namespace Drupal\picc_giftcard\Plugin\EntityReferenceSelection;

use Drupal\Core\Entity\Plugin\EntityReferenceSelection\DefaultSelection;
use Drupal\picc_giftcard\GiftcardCode;

/**
 * Finds gift cards by code, typed with or without dashes.
 *
 * Replaces the class of the default:commerce_giftcard selection plugin, in
 * picc_giftcard_entity_reference_selection_alter().
 */
class GiftcardSelection extends DefaultSelection {

  /**
   * {@inheritdoc}
   */
  protected function buildEntityQuery($match = NULL, $match_operator = 'CONTAINS') {
    if (is_string($match) && ($code = GiftcardCode::normalize($match)) !== '') {
      $match = $code;
    }
    return parent::buildEntityQuery($match, $match_operator);
  }

}
