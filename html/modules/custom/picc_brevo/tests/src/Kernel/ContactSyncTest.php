<?php

namespace Drupal\Tests\picc_brevo\Kernel;

use Brevo\Client\ApiException;
use Brevo\Client\Api\ContactsApi;
use Brevo\Client\Model\CreateContact;
use Brevo\Client\Model\GetExtendedContactDetails;
use Brevo\Client\Model\UpdateContact;
use Drupal\brevo\BrevoFactory;
use Drupal\KernelTests\KernelTestBase;
use Drupal\picc_brevo\ContactSync;
use Drupal\picc_brevo\Suppression;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;

/**
 * Tests adding contacts to Brevo against a fake contacts API.
 */
#[Group('picc_brevo')]
#[RunTestsInSeparateProcesses]
class ContactSyncTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'brevo', 'picc_brevo'];

  /**
   * The fake contacts API.
   */
  protected ContactsApi $api;

  /**
   * The opt-out record.
   */
  protected Suppression $suppression;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('picc_brevo', ['picc_brevo_suppression']);
    $this->installConfig(['picc_brevo']);
    $this->config('picc_brevo.settings')
      ->set('enabled', TRUE)
      ->set('mode', 'live')
      ->set('newsletter_list_id', 11)
      ->set('promotions_list_id', 22)
      ->set('test_list_id', 99)
      ->set('test_emails', "tester@example.com\n@test.example.org")
      ->save();
    $this->api = $this->createMock(ContactsApi::class);
    $this->suppression = $this->container->get('picc_brevo.suppression');
  }

  /**
   * Builds the service with the fake API.
   */
  protected function sync(): ContactSync {
    $factory = $this->createMock(BrevoFactory::class);
    $factory->method('createContactsApiClient')->willReturn($this->api);
    return new ContactSync(
      $factory,
      $this->container->get('config.factory'),
      $this->suppression,
      $this->container->get('datetime.time'),
      new NullLogger(),
      $this->container->get('state'),
      $this->container->get('http_client'),
    );
  }

  /**
   * A signup.
   */
  protected function contact(array $overrides = []): array {
    return $overrides + [
      'email' => '  Parent@Example.com ',
      'first_name' => 'Pat',
      'language' => 'fr',
      'interests' => ['camps'],
      'source' => 'newsletter_form',
      'consent_text' => 'Yes, I agree.',
      'lists' => ['newsletter', 'promotions'],
    ];
  }

  /**
   * Makes the fake API say Brevo doesn't have the contact.
   */
  protected function notInBrevo(): void {
    $this->api->method('getContactInfo')->willThrowException(new ApiException('Not found', 404));
  }

  /**
   * Makes the fake API return an existing contact.
   */
  protected function inBrevo(bool $blocklisted, array $interests = [], array $more = []): void {
    $this->api->method('getContactInfo')->willReturn(new GetExtendedContactDetails([
      'emailBlacklisted' => $blocklisted,
      'listIds' => [11],
      'attributes' => (object) (['INTERESTS' => $interests] + $more),
    ]));
  }

  /**
   * A registrant.
   */
  protected function registrant(string $date = '2026-07-01'): array {
    return ['email' => 'parent@example.com', 'first_name' => 'Pat', 'language' => 'en', 'last_registration' => strtotime($date)];
  }

  /**
   * Nothing goes to Brevo while the switch is off.
   */
  public function testDisabled(): void {
    $this->config('picc_brevo.settings')->set('enabled', FALSE)->save();
    $this->api->expects($this->never())->method('getContactInfo');
    $this->assertSame(ContactSync::DISABLED, $this->sync()->addWithExpressConsent($this->contact()));
  }

  /**
   * A new person is created on both lists with consent details.
   */
  public function testCreatesNewContact(): void {
    $this->suppression->add('parent@example.com', 'unsubscribed');
    $this->notInBrevo();
    $this->api->expects($this->once())->method('createContact')
      ->with($this->callback(function (CreateContact $body) {
        $a = $body->getAttributes();
        return $body->getEmail() === 'parent@example.com'
          && $body->getListIds() === [11, 22]
          && $body->getUpdateEnabled() === FALSE
          && $body->getEmailBlacklisted() === NULL
          && $a['CONSENT_TYPE'] === 'express'
          && $a['CONSENT_SOURCE'] === 'newsletter_form'
          && $a['CONSENT_TEXT'] === 'Yes, I agree.'
          && $a['LANGUAGE'] === 'fr'
          && $a['INTERESTS'] === ['Camps']
          && preg_match('/^\d{4}-\d{2}-\d{2}$/', $a['CONSENT_DATE']);
      }));
    $this->assertSame(ContactSync::CREATED, $this->sync()->addWithExpressConsent($this->contact()));
    // New express consent clears an old opt-out.
    $this->assertFalse($this->suppression->isSuppressed('parent@example.com'));
  }

  /**
   * A blocklisted contact is left alone.
   */
  public function testSkipsBlocklisted(): void {
    $this->inBrevo(TRUE);
    $this->api->expects($this->never())->method('updateContact');
    $this->api->expects($this->never())->method('createContact');
    $this->assertSame(ContactSync::BLOCKLISTED, $this->sync()->addWithExpressConsent($this->contact()));
  }

  /**
   * An existing contact keeps old interests and gains new ones.
   */
  public function testUpdatesExistingContact(): void {
    $this->inBrevo(FALSE, ['Club news', 'Not a real interest']);
    $this->api->expects($this->once())->method('updateContact')
      ->with($this->callback(function (UpdateContact $body) {
        return $body->getAttributes()['INTERESTS'] === ['Camps', 'Club news']
          && $body->getListIds() === [11, 22]
          && $body->getEmailBlacklisted() === NULL;
      }), 'parent@example.com', 'email_id');
    $this->assertSame(ContactSync::UPDATED, $this->sync()->addWithExpressConsent($this->contact()));
  }

  /**
   * A Brevo outage is passed up so the caller can retry.
   */
  public function testOutageThrows(): void {
    $this->api->method('getContactInfo')->willThrowException(new ApiException('Server error', 500));
    $this->expectException(ApiException::class);
    $this->sync()->addWithExpressConsent($this->contact());
  }

  /**
   * The opt-out record matches emails however they're typed.
   */
  public function testSuppressionNormalizes(): void {
    $this->suppression->add(' Someone@Example.COM', 'spam');
    $this->assertTrue($this->suppression->isSuppressed('someone@example.com'));
    $stored = \Drupal::database()->select('picc_brevo_suppression', 's')->fields('s')->execute()->fetchAssoc();
    $this->assertSame(hash('sha256', 'someone@example.com'), $stored['email_hash']);
    $this->assertSame('spam', $stored['reason']);
    $this->suppression->remove('SOMEONE@example.com');
    $this->assertFalse($this->suppression->isSuppressed('someone@example.com'));
  }

  /**
   * Test mode skips real emails without calling Brevo.
   */
  public function testTestModeSkipsRealEmails(): void {
    $this->config('picc_brevo.settings')->set('mode', 'test')->save();
    $this->api->expects($this->never())->method('getContactInfo');
    $this->api->expects($this->never())->method('createContact');
    $this->assertSame(ContactSync::SKIPPED_TEST, $this->sync()->addWithExpressConsent($this->contact()));
  }

  /**
   * Test mode puts allowed emails on the test list only.
   */
  public function testTestModeUsesTestList(): void {
    $this->config('picc_brevo.settings')->set('mode', 'test')->save();
    $this->notInBrevo();
    $this->api->expects($this->exactly(2))->method('createContact')
      ->with($this->callback(fn(CreateContact $body) => $body->getListIds() === [99]));
    $sync = $this->sync();
    $this->assertSame(ContactSync::CREATED, $sync->addWithExpressConsent($this->contact(['email' => 'Tester@Example.com'])));
    $this->assertSame(ContactSync::CREATED, $sync->addWithExpressConsent($this->contact(['email' => 'anyone@test.example.org'])));
    // A look-alike domain isn't allowed.
    $this->assertSame(ContactSync::SKIPPED_TEST, $sync->addWithExpressConsent($this->contact(['email' => 'x@nottest.example.org.invalid'])));
  }

  /**
   * A missing mode counts as test, so a site without the prod line is safe.
   */
  public function testMissingModeIsTest(): void {
    $this->config('picc_brevo.settings')->clear('mode')->save();
    $this->assertFalse($this->sync()->isLive());
  }

  /**
   * A rejected key is recorded for the status report, and cleared on success.
   */
  public function testRejectedKeyIsFlagged(): void {
    $this->api->method('getContactInfo')->willThrowException(new ApiException('Unauthorized', 401));
    try {
      $this->sync()->addWithExpressConsent($this->contact());
      $this->fail('Expected an exception.');
    }
    catch (ApiException $e) {
      $this->assertSame(401, $e->getCode());
    }
    $state = $this->container->get('state');
    $this->assertNotEmpty($state->get(ContactSync::AUTH_FAILED_STATE));

    $this->api = $this->createMock(ContactsApi::class);
    $this->notInBrevo();
    $this->sync()->addWithExpressConsent($this->contact());
    $this->assertNull($state->get(ContactSync::AUTH_FAILED_STATE));

    $requirements = $this->container->get('module_handler')->invoke('picc_brevo', 'runtime_requirements');
    $this->assertArrayHasKey('picc_brevo', $requirements);
  }

  /**
   * Interest keys and Brevo values map both ways.
   */
  public function testInterestMapping(): void {
    $sync = $this->sync();
    $this->assertSame(['Fundraising and events', 'Club news'], $sync->toBrevoInterests(['club_news', 'fundraising_events']));
    // Readable values, old keys and a comma string all map back to keys.
    $this->assertSame(['volunteering', 'camps'], $sync->interestKeysFromBrevo(['Volunteering', 'camps', 'Unknown']));
    $this->assertSame(['club_news', 'camps'], $sync->interestKeysFromBrevo('Club news,Camps'));
    $this->assertSame([], $sync->interestKeysFromBrevo(NULL));
  }

  /**
   * A new registrant gets implied consent on both lists.
   */
  public function testImpliedCreates(): void {
    $this->notInBrevo();
    $this->api->expects($this->once())->method('createContact')
      ->with($this->callback(function (CreateContact $body) {
        $a = $body->getAttributes();
        return $a['CONSENT_TYPE'] === 'implied' && $a['CONSENT_SOURCE'] === 'registration'
          && $a['LAST_REGISTRATION'] === '2026-07-01' && $a['CONSENT_DATE'] === '2026-07-01'
          && $body->getListIds() === [11, 22];
      }));
    $this->assertSame(ContactSync::CREATED, $this->sync()->addWithImpliedConsent($this->registrant()));
  }

  /**
   * An existing contact only gets a later registration date. Nothing else.
   */
  public function testImpliedOnlyMovesDateForward(): void {
    $this->inBrevo(FALSE, [], ['CONSENT_TYPE' => 'express', 'LAST_REGISTRATION' => '2026-03-01']);
    $this->api->expects($this->once())->method('updateContact')
      ->with($this->callback(fn(UpdateContact $body) => $body->getAttributes() === ['LAST_REGISTRATION' => '2026-07-01'] && $body->getListIds() === NULL));
    $this->assertSame(ContactSync::UPDATED, $this->sync()->addWithImpliedConsent($this->registrant()));
  }

  /**
   * An older registration changes nothing.
   */
  public function testImpliedIgnoresOlderDate(): void {
    $this->inBrevo(FALSE, [], ['CONSENT_TYPE' => 'implied', 'LAST_REGISTRATION' => '2026-09-01']);
    $this->api->expects($this->never())->method('updateContact');
    $this->assertSame(ContactSync::UNCHANGED, $this->sync()->addWithImpliedConsent($this->registrant()));
  }

  /**
   * Someone who opted out isn't added back by a registration.
   */
  public function testImpliedRespectsOptOut(): void {
    $this->suppression->add('parent@example.com', 'unsubscribed');
    $this->api->expects($this->never())->method('getContactInfo');
    $this->assertSame(ContactSync::SUPPRESSED, $this->sync()->addWithImpliedConsent($this->registrant()));
  }

  /**
   * Account deletion removes implied contacts only.
   */
  public function testRemoveIfImplied(): void {
    $this->inBrevo(FALSE, [], ['CONSENT_TYPE' => 'express']);
    $this->api->expects($this->never())->method('deleteContact');
    $this->assertFalse($this->sync()->removeIfImplied('parent@example.com'));
  }

  /**
   * Test mode never changes a contact that's on a real list.
   */
  public function testTestModeLeavesRealSubscribersAlone(): void {
    $this->config('picc_brevo.settings')->set('mode', 'test')->save();
    $this->api->method('getContactInfo')->willReturn(new GetExtendedContactDetails([
      'emailBlacklisted' => FALSE,
      'listIds' => [11, 99],
      'attributes' => (object) ['CONSENT_TYPE' => 'express'],
    ]));
    $this->api->expects($this->never())->method('updateContact');
    $this->api->expects($this->never())->method('deleteContact');
    $sync = $this->sync();
    $this->assertSame(ContactSync::SKIPPED_TEST, $sync->addWithExpressConsent($this->contact(['email' => 'tester@example.com'])));
    $this->assertSame(ContactSync::SKIPPED_TEST, $sync->addWithImpliedConsent(['email' => 'tester@example.com'] + $this->registrant()));
    $this->assertFalse($sync->removeIfImplied('tester@example.com'));
  }

}
