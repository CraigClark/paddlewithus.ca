<?php

namespace Drupal\picc_ext\Plugin\Validation\Constraint;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\picc_ext\HeadingAnchors;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates the PiccBannerHeadingLink constraint.
 *
 * Checks each banner button that links to "#x" against the ids in the same
 * translation's body: the heading ids the picc_heading_ids filter gives, and
 * any id already in the text. Only when the banner is on, since the buttons
 * don't show otherwise. Other links (pages, programs, other sites) aren't
 * checked.
 */
class BannerHeadingLinkConstraintValidator extends ConstraintValidator {

  /**
   * The button fields.
   */
  const FIELDS = ['field_banner_primary', 'field_banner_secondary'];

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $entity, Constraint $constraint): void {
    if (!$entity instanceof FieldableEntityInterface
      || !$entity->hasField('field_banner')
      || !$entity->hasField('body')
      || empty($entity->get('field_banner')->value)) {
      return;
    }
    $targets = NULL;
    foreach (static::FIELDS as $field_name) {
      if (!$entity->hasField($field_name) || $entity->get($field_name)->isEmpty()) {
        continue;
      }
      if (!preg_match('/^(?:internal:)?#(.+)$/', (string) $entity->get($field_name)->uri, $match)) {
        continue;
      }
      $targets ??= $this->targets((string) $entity->get('body')->value, $entity->language()->getId());
      if (!isset($targets[$match[1]])) {
        $this->context->buildViolation($constraint->message)
          ->setParameter('@button', (string) $entity->get($field_name)->getFieldDefinition()->getLabel())
          ->setParameter('%link', '#' . $match[1])
          ->atPath($field_name)
          ->addViolation();
      }
    }
  }

  /**
   * Returns the ids a link can land on in a body, as keys.
   */
  protected function targets(string $body, string $langcode): array {
    $html = HeadingAnchors::process($body, $langcode)['html'];
    $targets = [];
    if (str_contains($html, 'id=')) {
      foreach ((new \DOMXPath(Html::load($html)))->query('//*[@id]') as $element) {
        $targets[$element->getAttribute('id')] = TRUE;
      }
    }
    return $targets;
  }

}
