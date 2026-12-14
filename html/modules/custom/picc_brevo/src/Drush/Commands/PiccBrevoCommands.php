<?php

namespace Drupal\picc_brevo\Drush\Commands;

use Drupal\brevo\BrevoFactory;
use Drupal\Core\Config\ConfigFactoryInterface;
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
  ) {
    parent::__construct();
  }

  /**
   * Creates the contact attributes PICC uses in Brevo, if missing.
   */
  #[CLI\Command(name: 'picc-brevo:attributes')]
  public function attributes(): void {
    $created = $this->contactSync->ensureAttributes();
    $this->io()->success($created ? 'Created: ' . implode(', ', $created) : 'All attributes already exist.');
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

}
