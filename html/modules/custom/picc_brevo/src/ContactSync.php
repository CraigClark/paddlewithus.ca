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
use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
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
    'INTERESTS' => CreateAttribute::TYPE_MULTIPLE_CHOICE,
    'CONSENT_TYPE' => CreateAttribute::TYPE_TEXT,
    'CONSENT_SOURCE' => CreateAttribute::TYPE_TEXT,
    'CONSENT_DATE' => CreateAttribute::TYPE_DATE,
    'CONSENT_TEXT' => CreateAttribute::TYPE_TEXT,
    'LAST_REGISTRATION' => CreateAttribute::TYPE_DATE,
  ];

  /**
   * Interests: webform key => value stored in Brevo.
   *
   * Drupal uses the keys of the newsletter_signup webform's interests
   * element. Brevo stores the readable value, because a multiple-choice
   * attribute has no separate label and its preferences form shows the
   * value as the checkbox text. The values match the webform's English
   * labels.
   *
   * A key not listed here is dropped with a warning. To add an interest,
   * add it here and to the webform, then run drush picc-brevo:attributes.
   * Renaming a value needs --recreate=INTERESTS, which wipes interests on
   * every contact.
   */
  const INTEREST_OPTIONS = [
    'camps' => 'Camps',
    'volunteering' => 'Volunteering',
    'fundraising_events' => 'Fundraising and events',
    'club_news' => 'Club news',
  ];

  /**
   * Result codes.
   */
  const CREATED = 'created';
  const UPDATED = 'updated';
  const DISABLED = 'disabled';
  const BLOCKLISTED = 'blocklisted';
  const SKIPPED_TEST = 'skipped_test';
  const SUPPRESSED = 'suppressed';
  const UNCHANGED = 'unchanged';

  /**
   * State key: when Brevo last rejected the API key. Cleared on success.
   */
  const AUTH_FAILED_STATE = 'picc_brevo.auth_failed';

  public function __construct(
    protected readonly BrevoFactory $brevoFactory,
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly Suppression $suppression,
    protected readonly TimeInterface $time,
    protected readonly LoggerInterface $logger,
    protected readonly StateInterface $state,
    protected readonly ClientInterface $httpClient,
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
   * The real newsletter and promotions list IDs, whatever the mode.
   *
   * @return int[]
   *   The IDs that are set.
   */
  public function realListIds(): array {
    $config = $this->configFactory->get('picc_brevo.settings');
    return array_values(array_filter([
      (int) $config->get('newsletter_list_id'),
      (int) $config->get('promotions_list_id'),
    ]));
  }

  /**
   * Whether test mode must leave this Brevo contact alone.
   *
   * A test address can also be a real subscriber, for example someone's own
   * address once they tick the box on prod. Test mode never changes a
   * contact that's on, or has left, a real list.
   */
  public function isRealContactInTestMode(?array $existing): bool {
    if ($this->isLive() || $existing === NULL) {
      return FALSE;
    }
    $lists = array_merge($existing['listIds'] ?? [], $existing['listUnsubscribed'] ?? []);
    return (bool) array_intersect(array_map('intval', $lists), $this->realListIds());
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
   *   - consent_time: when consent was given, as a timestamp. Defaults to
   *     now. The backfill and the checkout queue pass the real time.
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
    return $this->callBrevo(fn() => $this->writeExpressConsent($email, $contact));
  }

  /**
   * Adds or updates a registrant on implied consent (CASL: a purchase).
   *
   * Only for people who never answered the checkout box: the backfill of
   * registrations from before the box existed. Implied consent lasts 2
   * years from the last registration, and the daily cleanup removes it
   * after that.
   *
   * On an existing contact this only moves LAST_REGISTRATION forward. It
   * never changes lists or consent: someone who left Promotions stays off
   * it, and express consent is never downgraded.
   *
   * @param array $contact
   *   Keys: email (required), first_name, last_name, language, and
   *   last_registration (timestamp, required).
   *
   * @return string
   *   One of the result constants.
   *
   * @throws \Brevo\Client\ApiException
   */
  public function addWithImpliedConsent(array $contact): string {
    if (!$this->isEnabled()) {
      return self::DISABLED;
    }
    $email = Suppression::normalize($contact['email'] ?? '');
    if ($email === '' || empty($contact['last_registration'])) {
      throw new \InvalidArgumentException('An email and a registration date are required.');
    }
    if (!$this->mayTouch($email)) {
      return self::SKIPPED_TEST;
    }
    // They left before. Only express consent brings them back.
    if ($this->suppression->isSuppressed($email)) {
      return self::SUPPRESSED;
    }
    return $this->callBrevo(fn() => $this->writeImpliedConsent($email, $contact));
  }

  /**
   * Creates or updates the contact. See addWithImpliedConsent().
   */
  protected function writeImpliedConsent(string $email, array $contact): string {
    $date = date('Y-m-d', (int) $contact['last_registration']);
    $api = $this->contactsApi();
    $existing = $this->getContact($api, $email);
    if ($this->isRealContactInTestMode($existing)) {
      return self::SKIPPED_TEST;
    }

    if ($existing === NULL) {
      $attributes = array_filter([
        'FIRSTNAME' => $contact['first_name'] ?? NULL,
        'LASTNAME' => $contact['last_name'] ?? NULL,
        'LANGUAGE' => $contact['language'] ?? NULL,
        'CONSENT_TYPE' => 'implied',
        'CONSENT_SOURCE' => 'registration',
        'CONSENT_DATE' => $date,
        'LAST_REGISTRATION' => $date,
      ], fn($value) => $value !== NULL && $value !== '');
      $api->createContact(new CreateContact([
        'email' => $email,
        'attributes' => $attributes,
        'listIds' => $this->listIds(['newsletter', 'promotions']),
        'updateEnabled' => FALSE,
      ]));
      $this->logger->info('Added a registrant to Brevo (implied consent).');
      return self::CREATED;
    }
    if ($existing['emailBlacklisted']) {
      return self::BLOCKLISTED;
    }
    $current = (string) ($existing['attributes']['LAST_REGISTRATION'] ?? '');
    if ($current !== '' && strtotime($current) >= strtotime($date)) {
      return self::UNCHANGED;
    }
    $api->updateContact(new UpdateContact([
      'attributes' => ['LAST_REGISTRATION' => $date],
    ]), $email, 'email_id');
    return self::UPDATED;
  }

  /**
   * Deletes a contact whose only consent was implied. Records nothing.
   *
   * For a deleted or cancelled account. Someone who signed up on a form or
   * ticked a box asked for email separately, so they stay.
   *
   * @return bool
   *   Whether a contact was deleted.
   */
  public function removeIfImplied(string $email): bool {
    if (!$this->isEnabled() || !$this->mayTouch($email)) {
      return FALSE;
    }
    return $this->callBrevo(function () use ($email) {
      $existing = $this->getContact($this->contactsApi(), Suppression::normalize($email));
      if ($this->isRealContactInTestMode($existing) || ($existing['attributes']['CONSENT_TYPE'] ?? NULL) !== 'implied') {
        return FALSE;
      }
      $this->contactsApi()->deleteContact(Suppression::normalize($email), 'email_id');
      $this->logger->info('Removed a registrant from Brevo after their account was deleted.');
      return TRUE;
    });
  }

  /**
   * Runs a Brevo call and keeps track of whether the API key works.
   *
   * A rejected key (401) is logged as an error and shown on the status
   * report, so a dead or expired key doesn't fail quietly. Brevo keys
   * expire after 90 days without use.
   */
  protected function callBrevo(callable $call): mixed {
    try {
      $result = $call();
    }
    catch (ApiException $e) {
      if ($e->getCode() === 401) {
        $this->state->set(self::AUTH_FAILED_STATE, $this->time->getRequestTime());
        $this->logger->error('Brevo rejected the API key (401). It may have expired or been revoked. Nothing is reaching Brevo until a working key is in settings.local.php.');
      }
      throw $e;
    }
    $this->state->delete(self::AUTH_FAILED_STATE);
    return $result;
  }

  /**
   * Creates or updates the contact. See addWithExpressConsent().
   */
  protected function writeExpressConsent(string $email, array $contact): string {

    $attributes = array_filter([
      'FIRSTNAME' => $contact['first_name'] ?? NULL,
      'LASTNAME' => $contact['last_name'] ?? NULL,
      'LANGUAGE' => $contact['language'] ?? NULL,
      'CONSENT_TYPE' => 'express',
      'CONSENT_SOURCE' => $contact['source'] ?? NULL,
      'CONSENT_DATE' => date('Y-m-d', (int) ($contact['consent_time'] ?? $this->time->getRequestTime())),
      'CONSENT_TEXT' => $contact['consent_text'] ?? NULL,
    ], fn($value) => $value !== NULL && $value !== '');
    $interests = $this->knownInterests($contact['interests'] ?? []);
    $list_ids = $this->listIds($contact['lists'] ?? ['newsletter', 'promotions']);

    $api = $this->contactsApi();
    $existing = $this->getContact($api, $email);
    if ($this->isRealContactInTestMode($existing)) {
      $this->logger->info('Test mode: left a contact alone because it is on a real list.');
      return self::SKIPPED_TEST;
    }

    if ($existing === NULL) {
      if ($interests) {
        $attributes['INTERESTS'] = $this->toBrevoInterests($interests);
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

    $old = $this->interestKeysFromBrevo($existing['attributes']['INTERESTS'] ?? []);
    $merged = $this->knownInterests(array_merge($old, $interests));
    if ($merged) {
      $attributes['INTERESTS'] = $this->toBrevoInterests($merged);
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
   * Keeps only known interest keys, in the order of INTEREST_OPTIONS.
   */
  protected function knownInterests(array $keys): array {
    $keys = array_unique(array_filter(array_map('trim', $keys)));
    $unknown = array_diff($keys, array_keys(self::INTEREST_OPTIONS));
    if ($unknown) {
      $this->logger->warning('Dropped interests Brevo does not know: @list. Add them to ContactSync::INTEREST_OPTIONS.', ['@list' => implode(', ', $unknown)]);
    }
    return array_values(array_intersect(array_keys(self::INTEREST_OPTIONS), $keys));
  }

  /**
   * Interest keys to the values Brevo stores.
   */
  public function toBrevoInterests(array $keys): array {
    return array_values(array_intersect_key(self::INTEREST_OPTIONS, array_flip($keys)));
  }

  /**
   * Values read from Brevo back to interest keys.
   *
   * Accepts the readable values, or keys from before the values were
   * readable. Anything else is ignored.
   */
  public function interestKeysFromBrevo(array|string|null $values): array {
    $values = is_array($values) ? $values : explode(',', (string) $values);
    $by_value = array_flip(self::INTEREST_OPTIONS);
    $keys = [];
    foreach ($values as $value) {
      $value = trim((string) $value);
      if (isset($by_value[$value])) {
        $keys[] = $by_value[$value];
      }
      elseif (isset(self::INTEREST_OPTIONS[$value])) {
        $keys[] = $value;
      }
    }
    return array_values(array_unique($keys));
  }

  /**
   * Creates the contact attributes this module needs, if missing.
   *
   * An attribute that exists with the wrong type is reported, not changed.
   * Brevo can't change a type: the attribute must be deleted and created
   * again, which wipes that value on every contact. Pass its name in
   * $recreate to do that.
   *
   * @param string[] $recreate
   *   Attribute names to delete and create again if their type is wrong.
   *
   * @return array
   *   Keys: created, recreated, wrong_type (name => what's wrong).
   */
  public function ensureAttributes(array $recreate = []): array {
    return $this->callBrevo(fn() => $this->syncAttributes($recreate));
  }

  /**
   * Creates or recreates attributes. See ensureAttributes().
   */
  protected function syncAttributes(array $recreate): array {
    $api = $this->brevoFactory->createAttributesApiClient();
    $have = $this->fetchNormalAttributes();
    $result = ['created' => [], 'recreated' => [], 'wrong_type' => []];
    $want_options = array_values(self::INTEREST_OPTIONS);
    foreach (self::ATTRIBUTES as $name => $type) {
      $problem = NULL;
      if (isset($have[$name])) {
        if ($have[$name]['type'] !== $type) {
          $problem = 'type ' . $have[$name]['type'];
        }
        elseif ($type === CreateAttribute::TYPE_MULTIPLE_CHOICE && $have[$name]['options'] !== $want_options) {
          $problem = 'options ' . implode(', ', $have[$name]['options']);
        }
        if ($problem === NULL) {
          continue;
        }
        if (!in_array($name, $recreate, TRUE)) {
          $result['wrong_type'][$name] = $problem;
          continue;
        }
        $api->deleteAttribute('normal', $name);
        $result['recreated'][] = $name;
      }
      else {
        $result['created'][] = $name;
      }
      $definition = ['type' => $type];
      if ($type === CreateAttribute::TYPE_MULTIPLE_CHOICE) {
        $definition['multiCategoryOptions'] = $want_options;
      }
      $api->createAttribute('normal', $name, new CreateAttribute($definition));
    }
    return $result;
  }

  /**
   * Lists the account's normal attributes and their types.
   *
   * Reads the API directly. The SDK's getAttributes() can't be used: its
   * GetAttributesAttributes model rejects the type "multiple-choice"
   * (brevo-php 2.0.14), so it throws once INTERESTS exists.
   *
   * @return array<string, array>
   *   Keyed by attribute name: type, and options for multiple-choice.
   *
   * @throws \Brevo\Client\ApiException
   */
  protected function fetchNormalAttributes(): array {
    $data = $this->apiGet('/contacts/attributes');
    $have = [];
    foreach ($data['attributes'] ?? [] as $attribute) {
      if (($attribute['category'] ?? '') === 'normal') {
        $options = [];
        foreach ($attribute['multiCategoryOptions'] ?? [] as $option) {
          $options[] = (string) (is_array($option) ? ($option['value'] ?? '') : $option);
        }
        $have[$attribute['name']] = [
          'type' => (string) ($attribute['type'] ?? ''),
          'options' => $options,
        ];
      }
    }
    return $have;
  }

  /**
   * GET from the Brevo API, decoded.
   *
   * Used where the SDK's models fail on real data, such as multiple-choice
   * attributes. Errors come back as ApiException, like the SDK, so
   * callBrevo() still spots a 401.
   *
   * @throws \Brevo\Client\ApiException
   */
  protected function apiGet(string $path, array $query = []): array {
    $key = (string) $this->configFactory->get('brevo.settings')->get('api_key');
    try {
      $response = $this->httpClient->request('GET', 'https://api.brevo.com/v3' . $path, [
        'headers' => ['api-key' => $key, 'accept' => 'application/json'],
        'query' => $query,
        'timeout' => 30,
      ]);
    }
    catch (ClientException $e) {
      throw new ApiException($e->getMessage(), $e->getResponse()->getStatusCode());
    }
    return json_decode((string) $response->getBody(), TRUE) ?? [];
  }

  /**
   * Every contact in the Brevo account, all pages, as arrays.
   *
   * Fetches everything before anyone acts on it: deleting while paging by
   * offset would skip contacts.
   *
   * @return array[]
   *   Contacts with email, emailBlacklisted, listIds, listUnsubscribed and
   *   attributes.
   */
  public function fetchAllContacts(): array {
    return $this->callBrevo(function () {
      $all = [];
      $limit = 500;
      for ($offset = 0; ; $offset += $limit) {
        $page = $this->apiGet('/contacts', ['limit' => $limit, 'offset' => $offset, 'sort' => 'asc']);
        $contacts = $page['contacts'] ?? [];
        array_push($all, ...$contacts);
        if (count($contacts) < $limit) {
          return $all;
        }
      }
    });
  }

  /**
   * Deletes a contact from Brevo. A contact already gone is fine.
   */
  public function deleteContact(string $email): void {
    $this->callBrevo(function () use ($email) {
      try {
        $this->contactsApi()->deleteContact(Suppression::normalize($email), 'email_id');
      }
      catch (ApiException $e) {
        if ($e->getCode() !== 404) {
          throw $e;
        }
      }
    });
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
      'listUnsubscribed' => $details->getListUnsubscribed() ?? [],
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
