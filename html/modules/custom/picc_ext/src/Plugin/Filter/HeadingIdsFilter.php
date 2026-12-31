<?php

namespace Drupal\picc_ext\Plugin\Filter;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\filter\Attribute\Filter;
use Drupal\filter\FilterProcessResult;
use Drupal\filter\Plugin\FilterBase;
use Drupal\filter\Plugin\FilterInterface;
use Drupal\picc_ext\HeadingAnchors;

/**
 * Gives every Heading 2 an id from its text, so buttons and lists link to it.
 *
 * Runs after "Limit allowed HTML", so the id isn't stripped. An embedded
 * block's text runs this filter on its own. See HeadingAnchors for the
 * rules.
 */
#[Filter(
  id: "picc_heading_ids",
  title: new TranslatableMarkup("Give each Heading 2 an id from its text"),
  type: FilterInterface::TYPE_TRANSFORM_IRREVERSIBLE,
  weight: 5
)]
class HeadingIdsFilter extends FilterBase {

  /**
   * {@inheritdoc}
   */
  public function process($text, $langcode) {
    return new FilterProcessResult(HeadingAnchors::process($text, $langcode)['html']);
  }

  /**
   * {@inheritdoc}
   */
  public function tips($long = FALSE) {
    return $this->t('Each Heading 2 gets an id from its text, so you can link to it with # and the heading, for example #our-camps.');
  }

}
