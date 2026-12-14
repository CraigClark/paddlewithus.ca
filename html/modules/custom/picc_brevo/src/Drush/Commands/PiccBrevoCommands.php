<?php

namespace Drupal\picc_brevo\Drush\Commands;

use Drupal\brevo\BrevoFactory;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\picc_brevo\Backfill;
use Drupal\picc_brevo\Cleanup;
use Drupal\picc_brevo\ContactSync;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for the PICC Brevo setup.
 */
class PiccBrevoCommands extends DrushCommands {

  public function __construct(
    protected readonly ContactSync $contactSync,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly BrevoFactory $brevoFactory,
    protected readonly Cleanup $cleanup,
    protected readonly Backfill $backfill,
  ) {
    parent::__construct();
  }

  /**
   * Creates the contact attributes PICC uses in Brevo, if missing.
   */
  #[CLI\Command(name: 'picc-brevo:attributes')]
  #[CLI\Option(name: 'recreate', description: 'Comma-separated attributes to delete and create again when their type is wrong. Wipes that value on every contact.')]
  #[CLI\Usage(name: 'picc-brevo:attributes --recreate=INTERESTS', description: 'Fix the type of INTERESTS.')]
  public function attributes(array $options = ['recreate' => '']): void {
    $recreate = array_filter(array_map('trim', explode(',', (string) $options['recreate'])));
    $result = $this->contactSync->ensureAttributes($recreate);
    if ($result['created']) {
      $this->io()->success('Created: ' . implode(', ', $result['created']));
    }
    if ($result['recreated']) {
      $this->io()->success('Deleted and created again: ' . implode(', ', $result['recreated']));
    }
    foreach ($result['wrong_type'] as $name => $problem) {
      $this->io()->warning("$name in Brevo doesn't match this module ($problem). Run with --recreate=$name to fix it. That wipes $name on every contact.");
    }
    if (!array_filter($result)) {
      $this->io()->success('All attributes exist and match this module.');
    }
  }

  /**
   * Lists the Brevo contact lists and their IDs.
   */
  #[CLI\Command(name: 'picc-brevo:lists')]
  public function lists(): void {
    $result = $this->brevoFactory->createListsApiClient()->getLists(50, 0);
    $rows = [];
    foreach ($result->getLists() ?? [] as $list) {
      $list = (array) $list;
      $rows[] = [$list['id'] ?? '', $list['name'] ?? '', $list['totalSubscribers'] ?? $list['uniqueSubscribers'] ?? ''];
    }
    $this->io()->table(['ID', 'Name', 'Contacts'], $rows);
  }

  /**
   * Adds one test contact with express consent, to check the setup.
   */
  #[CLI\Command(name: 'picc-brevo:test-contact')]
  #[CLI\Argument(name: 'email', description: 'A test address you control.')]
  #[CLI\Option(name: 'lists', description: 'Comma-separated list keys.')]
  public function testContact(string $email, array $options = ['lists' => 'newsletter,promotions']): void {
    $result = $this->contactSync->addWithExpressConsent([
      'email' => $email,
      'first_name' => 'Test',
      'language' => 'en',
      'interests' => ['club_news'],
      'source' => 'drush_test',
      'consent_text' => 'Test contact added from drush.',
      'lists' => array_filter(explode(',', $options['lists'])),
    ]);
    $this->io()->success("Result: $result");
  }

  /**
   * Removes people from Brevo who left, bounced or whose consent ran out.
   *
   * Run daily from the server's crontab. Prints counts only, never emails.
   */
  #[CLI\Command(name: 'picc-brevo:cleanup')]
  #[CLI\Option(name: 'dry-run', description: 'Only count what would happen.')]
  #[CLI\Option(name: 'force', description: 'Go past the safety limit on deletions.')]
  #[CLI\Usage(name: 'picc-brevo:cleanup --dry-run', description: 'See what the cleanup would do.')]
  public function cleanup(array $options = ['dry-run' => FALSE, 'force' => FALSE]): int {
    $result = $this->cleanup->run((bool) $options['dry-run'], (bool) $options['force']);
    $rows = [];
    foreach ($result['counts'] as $reason => $n) {
      $rows[] = [$reason, $n];
    }
    if ($rows) {
      $this->io()->table(['Reason', 'Contacts'], $rows);
    }
    switch ($result['status']) {
      case 'done':
        $this->io()->success("Removed {$result['deleted']} contacts.");
        return self::EXIT_SUCCESS;

      case 'dry_run':
        $this->io()->note('Dry run. Nothing was changed.');
        return self::EXIT_SUCCESS;

      case 'disabled':
        $this->io()->note('Sending to Brevo is off on this site. Nothing to do.');
        return self::EXIT_SUCCESS;

      case 'locked':
        $this->io()->warning('Another cleanup is running.');
        return self::EXIT_FAILURE;

      default:
        $this->io()->error('Stopped: too many deletions. See the log.');
        return self::EXIT_FAILURE;
    }
  }

  /**
   * Sends existing registrants and newsletter signups to Brevo.
   *
   * Counts only, unless --execute. Run once per site. Prints counts, never
   * emails.
   */
  #[CLI\Command(name: 'picc-brevo:backfill')]
  #[CLI\Option(name: 'execute', description: 'Send for real. Without it, only count.')]
  #[CLI\Option(name: 'new-wording-from', description: 'Date (YYYY-MM-DD) the "news, updates and offers" wording went live on this site. Signups before it are saved with the old wording. Without it, all signups are treated as old.')]
  #[CLI\Usage(name: 'picc-brevo:backfill', description: 'Count what the backfill would do.')]
  #[CLI\Usage(name: 'picc-brevo:backfill --execute --new-wording-from=2026-12-20', description: 'Run it.')]
  public function backfill(array $options = ['execute' => FALSE, 'new-wording-from' => NULL]): int {
    $execute = (bool) $options['execute'];
    $from = NULL;
    if (!empty($options['new-wording-from'])) {
      $from = strtotime($options['new-wording-from'] . ' 00:00:00');
      if ($from === FALSE) {
        $this->io()->error('new-wording-from must be a date like 2026-12-20.');
        return self::EXIT_FAILURE;
      }
    }
    // Signups first, so their express consent is in place. The registrant
    // pass then only moves LAST_REGISTRATION forward on anyone who already
    // exists.
    $results = ['Newsletter signups' => $this->backfill->runSignups($execute, $from)];
    $results['Registrants'] = $this->backfill->runRegistrants($execute);
    foreach ($results as $title => $counts) {
      $this->io()->section($title);
      $rows = [];
      foreach ($counts as $outcome => $n) {
        $rows[] = [$outcome, $n];
      }
      $this->io()->table(['Outcome', 'People'], $rows ?: [['none', 0]]);
    }
    if (!$execute) {
      $this->io()->note('Counts only. Nothing was sent. Add --execute to send.');
    }
    return self::EXIT_SUCCESS;
  }

}
