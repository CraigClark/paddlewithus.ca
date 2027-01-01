<?php

namespace Drupal\picc_notices\Drush\Commands;

use Drupal\picc_notices\NoticeStore;
use Drupal\picc_notices\Sender;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for PICC notices.
 */
class PiccNoticesCommands extends DrushCommands {

  public function __construct(
    protected readonly Sender $sender,
    protected readonly NoticeStore $store,
  ) {
    parent::__construct();
  }

  /**
   * Queues new welcome emails, then sends waiting notices under the limit.
   *
   * Run it from the server crontab every 15 minutes. Queueing here too means
   * a late registrant's welcome email doesn't wait for Drupal cron.
   */
  #[CLI\Command(name: 'picc-notices:send')]
  public function send(): void {
    $queued = $this->sender->queueWelcomes();
    $result = $this->sender->run();
    if (!empty($result['locked'])) {
      $this->io()->writeln('Another run is still sending. Nothing sent this time.');
      return;
    }
    $this->io()->writeln(sprintf('Queued %d welcome emails. Sent %d, failed %d, skipped %d (budget %d). %d waiting.', $queued, $result['sent'], $result['failed'], $result['skipped'], $result['budget'], $this->store->pendingCount()));
  }

  /**
   * Adds welcome emails for sessions starting soon. Cron does this daily.
   */
  #[CLI\Command(name: 'picc-notices:welcome')]
  public function welcome(): void {
    $this->io()->writeln(sprintf('Queued %d welcome emails.', $this->sender->queueWelcomes()));
  }

  /**
   * Shows the queue and the email counts for the last hour and day.
   */
  #[CLI\Command(name: 'picc-notices:status')]
  public function status(): void {
    $hour = $this->store->lastHour();
    $this->io()->writeln(sprintf('Waiting: %d. Last hour: %d emails, %d of them notices. Last 24 hours: %d emails. Budget now: %d.', $this->store->pendingCount(), $hour['all'], $hour['notice'], $this->store->lastDay()['all'], $this->sender->budget()));
  }

}
