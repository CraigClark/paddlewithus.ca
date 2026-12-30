<?php

namespace Drupal\picc_ext\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * A page with "Show a banner at the top of the page" on needs a primary image.
 *
 * Added to nodes by picc_ext_entity_type_alter(). It runs on form saves,
 * migrations, REST and drush. The form's conditional field only marks the
 * image required in the browser.
 */
#[Constraint(
  id: 'PiccBannerImageRequired',
  label: new TranslatableMarkup('Banner needs an image', [], ['context' => 'Validation']),
  type: ['entity'],
)]
class BannerImageRequiredConstraint extends SymfonyConstraint {

  /**
   * The message shown on the image field.
   */
  public string $message = 'Add a primary image to show a banner, or turn off "Show a banner at the top of the page".';

}
