<?php

namespace Drupal\picc_ext\Plugin\Validation\Constraint;

use Drupal\Core\Entity\FieldableEntityInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the PiccBannerImageRequired constraint.
 */
class BannerImageRequiredConstraintValidator extends ConstraintValidator {

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $entity, Constraint $constraint): void {
    // Only bundles with both fields: the page type today.
    if (!$entity instanceof FieldableEntityInterface
      || !$entity->hasField('field_banner')
      || !$entity->hasField('field_page_primary_image')) {
      return;
    }
    if (empty($entity->get('field_banner')->value) || !$entity->get('field_page_primary_image')->isEmpty()) {
      return;
    }
    $this->context->buildViolation($constraint->message)
      ->atPath('field_page_primary_image')
      ->addViolation();
  }

}
