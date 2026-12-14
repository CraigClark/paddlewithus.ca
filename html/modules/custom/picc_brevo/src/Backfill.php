<?php

namespace Drupal\picc_brevo;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Sends people who joined before the Brevo integration to Brevo.
 *
 * Two groups:
 * - Registrants: account holders with a completed program registration or
 *   gift card purchase, who never answered the checkout box. Implied
 *   consent, 2 years from their last one. Swim-test-only orders don't count.
 * - Newsletter signups still sitting in webform results. Express consent,
 *   dated when they signed up, with the wording they agreed to.
 *
 * Run once per site with drush picc-brevo:backfill, which does the signups
 * first. Safe to run again: existing contacts only move forward.
 */
class Backfill {

  /**
   * Order item types that count as a purchase for implied consent.
   */
  const PURCHASE_ITEM_TYPES = ['activity_registration', 'giftcard_purchase'];

  /**
   * The newsletter consent wording before December 2026, by language.
   *
   * Signups made before the wording changed agreed to this. It's saved as
   * their CONSENT_TEXT, because it's what they saw. It says "news and
   * updates", not offers, but they still go on both lists: the club judged
   * that people who want the newsletter want offers too, and they can
   * unsubscribe (decided December 14, 2026).
   */
  const OLD_CONSENT_TEXT = [
    'en' => 'Yes, I agree that Petrie Island Canoe Club can send me news and updates about the club by email. You can contact the club at petriecanoe@gmail.com. You can unsubscribe at any time.',
    'fr' => "Oui, j'accepte que le Club de canoë-kayak de l'île Petrie m'envoie des nouvelles et des mises à jour sur le club par courriel. Vous pouvez joindre le club à petriecanoe@gmail.com. Vous pouvez vous désabonner en tout temps.",
  ];

  public function __construct(
    protected readonly ContactSync $contactSync,
    protected readonly NewsletterChoice $newsletterChoice,
    protected readonly Connection $database,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Account holders with a qualifying purchase, and when their last was.
   *
   * @return array<int, int>
   *   Last purchase time, keyed by user ID.
   */
  public function registrants(): array {
    $query = $this->database->select('commerce_order', 'o');
    $query->join('commerce_order_item', 'oi', 'oi.order_id = o.order_id');
    $query->addField('o', 'uid');
    $query->addExpression('MAX(COALESCE(o.completed, o.placed, o.changed))', 'last');
    $query->condition('o.state', ['completed', 'fulfillment'], 'IN')
      ->condition('o.uid', 0, '>')
      ->condition('oi.type', self::PURCHASE_ITEM_TYPES, 'IN')
      ->groupBy('o.uid');
    return array_map('intval', $query->execute()->fetchAllKeyed());
  }

  /**
   * Backfills registrants.
   *
   * @return array<string, int>
   *   Count per outcome.
   */
  public function runRegistrants(bool $execute): array {
    $counts = [];
    $users = $this->entityTypeManager->getStorage('user');
    foreach ($this->registrants() as $uid => $last) {
      /** @var \Drupal\user\UserInterface|null $user */
      $user = $users->load($uid);
      $outcome = match (TRUE) {
        !$user || !$user->getEmail() => 'no_account',
        $user->isBlocked() => 'account_blocked',
        $this->newsletterChoice->get($uid) === NewsletterChoice::DECLINED => 'declined_at_checkout',
        $this->newsletterChoice->get($uid) === NewsletterChoice::ACCEPTED => 'ticked_at_checkout',
        !$this->contactSync->mayTouch($user->getEmail()) => ContactSync::SKIPPED_TEST,
        default => NULL,
      };
      if ($outcome === NULL) {
        $outcome = 'would_add';
        if ($execute) {
          $name = $user->hasField('field_name') ? $user->get('field_name')->first() : NULL;
          $language = $user->getPreferredLangcode();
          $outcome = $this->contactSync->addWithImpliedConsent([
            'email' => $user->getEmail(),
            'first_name' => $name?->given,
            'last_name' => $name?->family,
            'language' => in_array($language, ['en', 'fr'], TRUE) ? $language : 'en',
            'last_registration' => $last,
          ]);
        }
      }
      $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
    }
    return $counts;
  }

  /**
   * Backfills newsletter signups still in webform results.
   *
   * @param bool $execute
   *   Send for real. Otherwise only count.
   * @param int|null $new_wording_from
   *   When the new wording ("news, updates and offers") went live on this
   *   site, as a timestamp. Signups before it, or all signups when NULL,
   *   are saved with the old wording.
   *
   * @return array<string, int>
   *   Count per outcome.
   */
  public function runSignups(bool $execute, ?int $new_wording_from): array {
    $counts = [];
    $webform = $this->entityTypeManager->getStorage('webform')->load('newsletter_signup');
    /** @var \Drupal\picc_brevo\Plugin\WebformHandler\BrevoContactHandler|null $handler */
    $handler = $webform?->getHandlers('picc_brevo_contact')->getIterator()->current();
    if (!$handler) {
      return ['no_handler' => 1];
    }
    $storage = $this->entityTypeManager->getStorage('webform_submission');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('webform_id', 'newsletter_signup')
      ->condition('in_draft', 0)
      ->sort('created')
      ->execute();
    foreach ($storage->loadMultiple($ids) as $submission) {
      $contact = $handler->buildContact($submission);
      if ($contact === NULL) {
        $outcome = 'no_consent';
      }
      elseif (!$this->contactSync->mayTouch($contact['email'])) {
        $outcome = ContactSync::SKIPPED_TEST;
      }
      else {
        $created = (int) $submission->getCreatedTime();
        $old = $new_wording_from === NULL || $created < $new_wording_from;
        $contact['consent_time'] = $created;
        if ($old) {
          $language = $submission->language()->getId() === 'fr' ? 'fr' : 'en';
          $contact['consent_text'] = self::OLD_CONSENT_TEXT[$language];
        }
        $outcome = $old ? 'would_add_old_wording' : 'would_add_new_wording';
        if ($execute) {
          $outcome = $this->contactSync->addWithExpressConsent($contact);
          if (in_array($outcome, [ContactSync::CREATED, ContactSync::UPDATED], TRUE) && $handler->getConfiguration()['settings']['delete_submission']) {
            $submission->delete();
          }
        }
      }
      $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
    }
    return $counts;
  }

}
