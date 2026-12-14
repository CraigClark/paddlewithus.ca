<?php

namespace Drupal\picc_brevo;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\State\StateInterface;
use Psr\Log\LoggerInterface;

/**
 * The daily cleanup: removes people from Brevo who shouldn't be there.
 *
 * Runs from drush (picc-brevo:cleanup) on the server's crontab, never from
 * Drupal's cron: automated_cron fires on page loads on every site, dev and
 * local included.
 *
 * Removes:
 * - blocklisted contacts (unsubscribed from everything, spam complaint,
 *   bounce): opt-out recorded, then deleted.
 * - contacts on none of our lists (left every list through the preferences
 *   form): opt-out recorded, then deleted.
 * - implied consent more than 2 years after the last registration: deleted,
 *   nothing recorded, because expiry isn't an opt-out.
 *
 * Reads consent from Brevo, not Drupal, so an address left behind by an
 * account email change still expires.
 */
class Cleanup {

  /**
   * Decisions.
   */
  const KEEP = 'keep';
  const SUPPRESS_DELETE = 'suppress_delete';
  const DELETE = 'delete';

  /**
   * How long implied consent lasts after the last registration.
   */
  const IMPLIED_MONTHS = 24;

  /**
   * State key: when the cleanup last finished without errors.
   */
  const LAST_RUN_STATE = 'picc_brevo.cleanup_last_run';

  /**
   * Refuse to delete more than this share of our contacts in one run.
   */
  const MAX_DELETE_SHARE = 0.2;

  /**
   * Below this many deletions the share limit doesn't apply.
   */
  const MAX_DELETE_FLOOR = 10;

  public function __construct(
    protected readonly ContactSync $contactSync,
    protected readonly Suppression $suppression,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly StateInterface $state,
    protected readonly LockBackendInterface $lock,
    protected readonly TimeInterface $time,
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * Decides what to do with one contact.
   *
   * @param array $contact
   *   A contact from ContactSync::fetchAllContacts().
   * @param bool $live
   *   Whether this site is in live mode.
   * @param int[] $our_lists
   *   The lists that count as subscribed in this mode: 3 and 4 when live,
   *   the test list in test mode.
   * @param int $test_list
   *   The test list ID.
   * @param int[] $real_lists
   *   The real newsletter and promotions lists. Test mode never touches a
   *   contact on, or unsubscribed from, one of them.
   * @param callable $may_touch
   *   Takes an email, says whether this site may change it.
   * @param int $now
   *   The current time.
   *
   * @return array
   *   Keys: action (one of the constants), reason.
   */
  public static function decide(array $contact, bool $live, array $our_lists, int $test_list, array $real_lists, callable $may_touch, int $now): array {
    $attributes = (array) ($contact['attributes'] ?? []);
    $email = (string) ($contact['email'] ?? '');
    $lists = array_map('intval', (array) ($contact['listIds'] ?? []));
    $unsubscribed = array_map('intval', (array) ($contact['listUnsubscribed'] ?? []));

    // Only contacts Drupal created. Anything else in the account is left
    // alone.
    if (empty($attributes['CONSENT_TYPE']) || $email === '') {
      return ['action' => self::KEEP, 'reason' => 'not_ours'];
    }
    // Test mode only touches allowlisted test addresses, and never one that
    // is also a real subscriber (or was one).
    if (!$may_touch($email)) {
      return ['action' => self::KEEP, 'reason' => 'not_allowed_here'];
    }
    if (!$live && array_intersect(array_merge($lists, $unsubscribed), $real_lists)) {
      return ['action' => self::KEEP, 'reason' => 'real_contact'];
    }
    // Live mode leaves test contacts alone. Otherwise prod would delete
    // them and record a test address as an opt-out.
    if ($live && $test_list > 0 && (in_array($test_list, $lists, TRUE) || in_array($test_list, $unsubscribed, TRUE))) {
      return ['action' => self::KEEP, 'reason' => 'test_contact'];
    }
    if (!empty($contact['emailBlacklisted'])) {
      return ['action' => self::SUPPRESS_DELETE, 'reason' => 'blocklisted'];
    }
    if (!array_intersect($lists, $our_lists)) {
      return ['action' => self::SUPPRESS_DELETE, 'reason' => 'left_all_lists'];
    }
    if ($attributes['CONSENT_TYPE'] === 'implied') {
      $last = $attributes['LAST_REGISTRATION'] ?? NULL;
      $last_time = $last ? strtotime((string) $last) : FALSE;
      if ($last_time === FALSE) {
        return ['action' => self::KEEP, 'reason' => 'implied_no_date'];
      }
      if ($last_time < strtotime('-' . self::IMPLIED_MONTHS . ' months', $now)) {
        return ['action' => self::DELETE, 'reason' => 'implied_expired'];
      }
    }
    return ['action' => self::KEEP, 'reason' => 'subscribed'];
  }

  /**
   * Runs the cleanup.
   *
   * @param bool $dry_run
   *   Only count what would happen.
   * @param bool $force
   *   Go ahead even past the safety limit on deletions.
   *
   * @return array
   *   Keys: counts (reason => number), deleted (number), status (done,
   *   dry_run, too_many, locked, disabled).
   */
  public function run(bool $dry_run = TRUE, bool $force = FALSE): array {
    if (!$this->contactSync->isEnabled()) {
      return ['status' => 'disabled', 'counts' => [], 'deleted' => 0];
    }
    if (!$this->lock->acquire('picc_brevo_cleanup', 600)) {
      return ['status' => 'locked', 'counts' => [], 'deleted' => 0];
    }
    try {
      return $this->doRun($dry_run, $force);
    }
    finally {
      $this->lock->release('picc_brevo_cleanup');
    }
  }

  /**
   * See run().
   */
  protected function doRun(bool $dry_run, bool $force): array {
    $config = $this->configFactory->get('picc_brevo.settings');
    $live = $this->contactSync->isLive();
    $our_lists = $this->contactSync->listIds(['newsletter', 'promotions']);
    $test_list = (int) $config->get('test_list_id');
    $real_lists = $this->contactSync->realListIds();
    $may_touch = fn(string $email) => $this->contactSync->mayTouch($email);
    $now = $this->time->getRequestTime();

    if (!$our_lists) {
      throw new \RuntimeException('No list IDs are set, so the cleanup cannot tell who is subscribed.');
    }

    $contacts = $this->contactSync->fetchAllContacts();
    $counts = [];
    $todo = [];
    $ours = 0;
    foreach ($contacts as $contact) {
      $decision = self::decide($contact, $live, $our_lists, $test_list, $real_lists, $may_touch, $now);
      $counts[$decision['reason']] = ($counts[$decision['reason']] ?? 0) + 1;
      if (!in_array($decision['reason'], ['not_ours', 'not_allowed_here', 'test_contact', 'real_contact'], TRUE)) {
        $ours++;
      }
      if ($decision['action'] !== self::KEEP) {
        $todo[] = [$contact['email'], $decision];
      }
    }

    $limit = max(self::MAX_DELETE_FLOOR, (int) floor($ours * self::MAX_DELETE_SHARE));
    if (count($todo) > $limit && !$force) {
      $this->logger->error('Cleanup stopped: it would delete @n of @ours contacts, more than the limit of @limit. Check for a problem, then run drush picc-brevo:cleanup --force if it is right.', [
        '@n' => count($todo),
        '@ours' => $ours,
        '@limit' => $limit,
      ]);
      return ['status' => 'too_many', 'counts' => $counts, 'deleted' => 0];
    }
    if ($dry_run) {
      return ['status' => 'dry_run', 'counts' => $counts, 'deleted' => 0];
    }

    $deleted = 0;
    foreach ($todo as [$email, $decision]) {
      // Record the opt-out before deleting: if the delete fails, the person
      // is still protected from being re-added.
      if ($decision['action'] === self::SUPPRESS_DELETE) {
        $this->suppression->add($email, $decision['reason']);
      }
      $this->contactSync->deleteContact($email);
      $deleted++;
    }
    $this->state->set(self::LAST_RUN_STATE, $now);
    $this->logger->info('Cleanup removed @n contacts from Brevo.', ['@n' => $deleted]);
    return ['status' => 'done', 'counts' => $counts, 'deleted' => $deleted];
  }

}
