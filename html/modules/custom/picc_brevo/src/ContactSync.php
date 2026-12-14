<?php

namespace Drupal\picc_brevo;

use Brevo\Client\ApiException;
use Brevo\Client\Api\ContactsApi;
use Brevo\Client\Model\CreateAttribute;
use Brevo\Client\Model\CreateContact;
use Brevo\Client\Model\UpdateContact;
use Drupal\brevo\BrevoFactory;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Adds and updates contacts in Brevo.
 *
 * Nothing here ever sends emailBlacklisted: false. Brevo only learns about
 * people through this class, which is what makes deleting contacts in Brevo
 * safe.
 *
 * Dev and local share the live Brevo account, so the module starts in test
 * mode. In test mode it only writes to the test list, and only for emails on
 * the test allowlist. Anything else is skipped without calling Brevo. Only
 * prod sets mode to live, in settings.local.php:
 * @code
 * $config['picc_brevo.settings']['mode'] = 'live';
 * @endcode
 */
class ContactSync {

  /**
   * Contact attributes this module uses, by name and Brevo type.
   *
   * FIRSTNAME and LASTNAME already exist in every Brevo account.
   */
  const ATTRIBUTES = [
    'LANGUAGE' => CreateAttribute::TYPE_TEXT,
    'INTERESTS' => CreateAttribute::TYPE_TEXT,
    'CONSENT_TYPE' => CreateAttribute::TYPE_TEXT,
    'CONSENT_SOURCE' => CreateAttribute::TYPE_TEXT,
    'CONSENT_DATE' => CreateAttribute::TYPE_DATE,
    'CONSENT_TEXT' => CreateAttribute::TYPE_TEXT,
    'LAST_REGISTRATION' => CreateAttribute::TYPE_DATE,
  ];

  /**
   * Result codes.
   */
  const CREATED = 'created';
  const UPDATED = 'updated';
  const DISABLED = 'disabled';
  const BLOCKLISTED = 'blocklisted';
  const SKIPPED_TEST = 'skipped_test';

  public function __construct(
    protected readonly BrevoFactory $brevoFactory,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly Suppression $suppression,
    protected readonly TimeInterface $time,
    protected readonly LoggerInterface $logger,
  ) {}

  /**
   * Whether sending to Brevo is switched on.
   */
  public function isEnabled(): bool {
    return (bool) $this->configFactory->get('picc_brevo.settings')->get('enabled');
  }

  /**
   * Whether this site may touch live contacts. Only prod.
   */
  public function isLive(): bool {
    return $this->configFactory->get('picc_brevo.settings')->get('mode') === 'live';
  }

  /**
   * Whether this site may write to Brevo for this email.
   *
   * Live: any email. Test: only emails on the test allowlist.
   */
  public function mayTouch(string $email): bool {
    if ($this->isLive()) {
      return TRUE;
    }
    $email = Suppression::normalize($email);
    $lines = preg_split('/\R/', (string) $this->configFactory->get('picc_brevo.settings')->get('test_emails'));
    foreach ($lines as $line) {
      $line = Suppression::normalize($line);
      if ($line === '') {
        continue;
      }
      if ($line === $email || (str_starts_with($line, '@') && str_ends_with($email, $line))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Maps list keys (newsletter, promotions) to Brevo list IDs.
   *
   * In test mode every key maps to the test list.
   *
   * @return int[]
   *   The IDs that are set. A list with no ID yet is left out.
   */
  public function listIds(array $keys): array {
    $config = $this->configFactory->get('picc_brevo.settings');
    if (!$this->isLive()) {
      $id = (int) $config->get('test_list_id');
      return $keys && $id > 0 ? [$id] : [];
    }
    $ids = [];
    foreach ($keys as $key) {
      $id = (int) $config->get($key . '_list_id');
      if ($id > 0) {
        $ids[] = $id;
      }
    }
    return $ids;
  }

  /**
   * Adds or updates someone who gave express consent.
   *
   * Express consent comes from a signup form or the checkout box. It clears
   * any earlier opt-out, since the person has just asked to hear from us.
   *
   * @param array $contact
   *   Keys:
   *   - email (required)
   *   - first_name, last_name
   *   - language: en or fr
   *   - interests: list of interest keys
   *   - source: where consent came from, such as newsletter_form
   *   - consent_text: the wording they agreed to
   *   - lists: list keys, such as ['newsletter', 'promotions']
   *
   * @return string
   *   One of the result constants.
   *
   * @throws \Brevo\Client\ApiException
   *   When Brevo can't be reached or refuses the request. The caller retries.
   */
  public function addWithExpressConsent(array $contact): string {
    if (!$this->isEnabled()) {
      return self::DISABLED;
    }
    $email = Suppression::normalize($contact['email'] ?? '');
    if ($email === '') {
      throw new \InvalidArgumentException('An email is required.');
    }
    if (!$this->mayTouch($email)) {
      $this->logger->info('Test mode: skipped an email that is not on the test allowlist.');
      return self::SKIPPED_TEST;
    }

    $attributes = array_filter([
      'FIRSTNAME' => $contact['first_name'] ?? NULL,
      'LASTNAME' => $contact['last_name'] ?? NULL,
      'LANGUAGE' => $contact['language'] ?? NULL,
      'CONSENT_TYPE' => 'express',
      'CONSENT_SOURCE' => $contact['source'] ?? NULL,
      'CONSENT_DATE' => date('Y-m-d', $this->time->getRequestTime()),
      'CONSENT_TEXT' => $contact['consent_text'] ?? NULL,
    ], fn($value) => $value !== NULL && $value !== '');
    $interests = array_values(array_filter($contact['interests'] ?? []));
    $list_ids = $this->listIds($contact['lists'] ?? ['newsletter', 'promotions']);

    $api = $this->contactsApi();
    $existing = $this->getContact($api, $email);

    if ($existing === NULL) {
      if ($interests) {
        $attributes['INTERESTS'] = implode(',', $interests);
      }
      $api->createContact(new CreateContact([
        'email' => $email,
        'attributes' => $attributes,
        'listIds' => $list_ids,
        'updateEnabled' => FALSE,
      ]));
      $this->suppression->remove($email);
      $this->logger->info('Added a contact to Brevo (@source).', ['@source' => $attributes['CONSENT_SOURCE'] ?? 'unknown']);
      return self::CREATED;
    }

    // Brevo blocklisted them: they unsubscribed from everything, marked us
    // as spam or bounced. The daily cleanup removes these contacts. We
    // never lift a blocklist from Drupal.
    if ($existing['emailBlacklisted']) {
      $this->logger->notice('Skipped a signup for a contact Brevo has blocklisted.');
      return self::BLOCKLISTED;
    }

    $old = array_filter(explode(',', (string) ($existing['attributes']['INTERESTS'] ?? '')));
    $merged = array_values(array_unique(array_merge($old, $interests)));
    if ($merged) {
      $attributes['INTERESTS'] = implode(',', $merged);
    }
    $api->updateContact(new UpdateContact([
      'attributes' => $attributes,
      'listIds' => $list_ids,
    ]), $email, 'email_id');
    $this->suppression->remove($email);
    $this->logger->info('Updated a contact in Brevo (@source).', ['@source' => $attributes['CONSENT_SOURCE'] ?? 'unknown']);
    return self::UPDATED;
  }

  /**
   * Creates the contact attributes this module needs, if missing.
   *
   * @return string[]
   *   Names of the attributes created.
   */
  public function ensureAttributes(): array {
    $api = $this->brevoFactory->createAttributesApiClient();
    $have = [];
    foreach ($api->getAttributes()->getAttributes() ?? [] as $attribute) {
      $have[] = $attribute->getName();
    }
    $created = [];
    foreach (self::ATTRIBUTES as $name => $type) {
      if (in_array($name, $have, TRUE)) {
        continue;
      }
      $api->createAttribute(new CreateAttribute(['type' => $type]), 'normal', $name);
      $created[] = $name;
    }
    return $created;
  }

  /**
   * Gets a contact from Brevo, or NULL when Brevo doesn't have it.
   *
   * @return array|null
   *   Keys: emailBlacklisted (bool), listIds (int[]), attributes (array).
   */
  protected function getContact(ContactsApi $api, string $email): ?array {
    try {
      $details = $api->getContactInfo($email, 'email_id');
    }
    catch (ApiException $e) {
      if ($e->getCode() === 404) {
        return NULL;
      }
      throw $e;
    }
    return [
      'emailBlacklisted' => (bool) $details->getEmailBlacklisted(),
      'listIds' => $details->getListIds() ?? [],
      'attributes' => (array) $details->getAttributes(),
    ];
  }

  /**
   * The Brevo contacts API client.
   */
  protected function contactsApi(): ContactsApi {
    $api = $this->brevoFactory->createContactsApiClient();
    if (!$api instanceof ContactsApi) {
      throw new \RuntimeException('The Brevo library is not installed.');
    }
    return $api;
  }

}
