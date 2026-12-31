<?php

namespace Drupal\picc_ext\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * A banner button that links to "#heading" needs that heading on the page.
 *
 * Heading ids come from the heading's text (HeadingAnchors), so renaming a
 * heading changes its id. This stops the save, so a rename can't silently
 * break a button. Added to nodes by picc_ext_entity_type_alter().
 */
#[Constraint(
  id: 'PiccBannerHeadingLink',
  label: new TranslatableMarkup('Banner button heading link', [], ['context' => 'Validation']),
  type: ['entity'],
)]
class BannerHeadingLinkConstraint extends SymfonyConstraint {

  /**
   * The message shown on the button field.
   */
  public string $message = 'The "@button" links to %link, but no Heading 2 on this page has that link now. If you renamed or removed that heading, change the button link to match.';

}
