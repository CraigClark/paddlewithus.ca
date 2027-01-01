<?php

namespace Drupal\Tests\picc_notices\Kernel;

use Drupal\picc_notices\NoticeStore;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use Drupal\webform\WebformSubmissionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests messages to families, the hourly limit and access.
 */
#[Group('picc_notices')]
#[RunTestsInSeparateProcesses]
class MessageTest extends NoticesKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The same element names as config/sync, with the real handler.
    $webform = Webform::create([
      'id' => 'program_notice',
      'title' => 'Message to families',
      'elements' => "audience:\n  '#type': radios\n  '#options':\n    sessions: Sessions\n    dates: Dates\nsessions:\n  '#type': webform_entity_checkboxes\n  '#target_type': commerce_product_variation\n  '#selection_handler': 'default:commerce_product_variation'\ndate_from:\n  '#type': date\ndate_to:\n  '#type': date\nsubject_en:\n  '#type': textfield\nbody_en:\n  '#type': text_format\nsubject_fr:\n  '#type': textfield\nbody_fr:\n  '#type': text_format\ntest_only:\n  '#type': checkbox\n",
    ]);
    $webform->addWebformHandler($this->container->get('plugin.manager.webform.handler')->createInstance('picc_program_notice', ['id' => 'picc_program_notice', 'handler_id' => 'picc_program_notice', 'status' => TRUE, 'weight' => 0, 'settings' => []]));
    $webform->save();
  }

  /**
   * Saves a message the way the webform does.
   */
  protected function message(array $data): WebformSubmissionInterface {
    $submission = WebformSubmission::create(['webform_id' => 'program_notice', 'data' => $data + [
      'subject_en' => 'Bring a warm layer',
      'body_en' => ['value' => '<p>Please send {children} with a hat.</p>', 'format' => 'basic_html'],
    ]]);
    $submission->save();
    return $submission;
  }

  /**
   * Families in different camps and sessions get the same message, once each.
   */
  public function testSessionsAcrossPrograms(): void {
    $camp = $this->createProgram('Camp');
    $sprint = $this->createProgram('Sprint');
    $week1 = $this->createSession($camp, 3, 7);
    $week2 = $this->createSession($camp, 10, 14);
    $u12 = $this->createSession($sprint, -10, 60);
    $unpicked = $this->createSession($camp, 17, 21);

    $both = $this->createFamily('both@example.com');
    $this->registerChild($both, $week1);
    $this->registerChild($both, $u12);
    $this->registerChild($this->createFamily('week2@example.com'), $week2, 2);
    $this->registerChild($this->createFamily('cancelled@example.com'), $week2, 1, 'canceled');
    $this->registerChild($this->createFamily('unpicked@example.com'), $unpicked);

    $submission = $this->message(['audience' => 'sessions', 'sessions' => [$week1->id(), $week2->id(), $u12->id()]]);
    $this->assertSame([NoticeStore::PENDING => 2], $this->counts('message', (int) $submission->id()));

    $this->container->get('picc_notices.sender')->run();
    $sent = array_column($this->mailer()->sent, 'body', 'to');
    $this->assertSame(['both@example.com', 'week2@example.com'], array_keys($sent));
    $this->assertMatchesRegularExpression('/send Participant #\d+ and Participant #\d+ with a hat/', $sent['both@example.com'], 'A family in 2 picked sessions gets 1 email naming each child.');
    $this->assertSame([NoticeStore::SENT => 2], $this->counts('message', (int) $submission->id()));
  }

  /**
   * "Every session on these days" includes overlapping sessions and swim tests.
   */
  public function testDates(): void {
    $camp = $this->createProgram('Camp');
    $swim = $this->createProgram('Swim tests');
    $this->registerChild($this->createFamily('during@example.com'), $this->createSession($camp, 0, 4));
    $this->registerChild($this->createFamily('long@example.com'), $this->createSession($camp, -30, 30));
    $this->registerChild($this->createFamily('swim@example.com'), $this->createSwimSlot($swim, 2));
    $this->registerChild($this->createFamily('after@example.com'), $this->createSession($camp, 5, 9));
    $this->registerChild($this->createFamily('swimlater@example.com'), $this->createSwimSlot($swim, 8));

    $submission = $this->message(['audience' => 'dates', 'date_from' => $this->day(1), 'date_to' => $this->day(3)]);
    $this->container->get('picc_notices.sender')->run();
    $to = array_column($this->mailer()->sent, 'to');
    sort($to);
    $this->assertSame(['during@example.com', 'long@example.com', 'swim@example.com'], $to);

    // A single day: "to" left empty.
    $sessions = $this->container->get('picc_notices.sender')->messageSessions(['audience' => 'dates', 'date_from' => $this->day(6), 'date_to' => '']);
    $this->assertCount(2, $sessions, 'The long session and the session starting day 5.');
    $this->assertNotEmpty($submission->id());
  }

  /**
   * A test goes only to the writer. Stopping and deleting work.
   */
  public function testTestStopAndDelete(): void {
    $camp = $this->createProgram('Camp');
    $session = $this->createSession($camp, 3, 7);
    foreach (range(1, 3) as $i) {
      $this->registerChild($this->createFamily("family$i@example.com"), $session);
    }
    $writer = $this->createUser(['send program notices'], NULL, FALSE, ['mail' => 'coach@example.com']);
    $this->setCurrentUser($writer);

    $test = $this->message(['audience' => 'sessions', 'sessions' => [$session->id()], 'test_only' => 1]);
    $this->assertSame([], $this->counts('message', (int) $test->id()), 'A test queues nothing.');
    $this->assertSame(['coach@example.com'], array_column($this->mailer()->sent, 'to'));
    $this->assertStringStartsWith('[TEST] ', $this->mailer()->sent[0]['subject']);

    $real = $this->message(['audience' => 'sessions', 'sessions' => [$session->id()]]);
    $store = $this->container->get('picc_notices.store');
    $this->assertSame(3, $store->cancelMessage((int) $real->id()));
    $this->assertSame(0, $this->container->get('picc_notices.sender')->run()['sent']);
    $this->assertSame([NoticeStore::CANCELLED => 3], $this->counts('message', (int) $real->id()));

    $real->delete();
    $this->assertSame([], $this->counts('message', (int) $real->id()), 'Deleting the message deletes its send records.');
  }

  /**
   * Notices wait for other site mail, the hourly cap and the pause switch.
   */
  public function testHourlyLimit(): void {
    $camp = $this->createProgram('Camp');
    $session = $this->createSession($camp, 3, 7);
    foreach (range(1, 25) as $i) {
      $this->registerChild($this->createFamily("f$i@example.com"), $session);
    }
    $this->message(['audience' => 'sessions', 'sessions' => [$session->id()]]);
    $sender = $this->container->get('picc_notices.sender');
    $store = $this->container->get('picc_notices.store');

    // 10 a run by default.
    $this->assertSame(10, $sender->run()['sent']);

    // Receipts and waivers this hour leave less room.
    for ($i = 0; $i < 65; $i++) {
      $store->logMail(FALSE);
    }
    // 75 sent this hour (65 + 10 notices), ceiling 80.
    $this->assertSame(5, $sender->budget());
    $this->assertSame(5, $sender->run()['sent']);
    $this->assertSame(0, $sender->run()['sent'], 'The ceiling is reached.');

    \Drupal::database()->truncate('picc_notices_mail_log')->execute();
    $this->config('picc_notices.settings')->set('paused', TRUE)->save();
    $this->assertSame(0, $sender->run()['sent'], 'Paused.');
    $this->config('picc_notices.settings')->set('paused', FALSE)->save();
    $this->assertSame(10, $sender->run()['sent']);
    $this->assertSame(0, $store->pendingCount());
  }

  /**
   * Notices stop at the daily ceiling, counted over a rolling 24 hours.
   */
  public function testDailyLimit(): void {
    $camp = $this->createProgram('Camp');
    $session = $this->createSession($camp, 3, 7);
    foreach (range(1, 12) as $i) {
      $this->registerChild($this->createFamily("d$i@example.com"), $session);
    }
    $this->message(['audience' => 'sessions', 'sessions' => [$session->id()]]);
    $sender = $this->container->get('picc_notices.sender');
    $store = $this->container->get('picc_notices.store');
    $this->assertSame(1500, $this->config('picc_notices.settings')->get('daily_ceiling'), 'The default leaves 500 of 2,000 for receipts.');
    // A lower ceiling keeps the test small.
    $this->config('picc_notices.settings')->set('daily_ceiling', 300)->save();

    // Emails from 2 to 23 hours ago count for the day, not the hour. Older
    // ones don't count at all.
    $now = \Drupal::time()->getCurrentTime();
    $insert = \Drupal::database()->insert('picc_notices_mail_log')->fields(['sent', 'notice']);
    for ($i = 0; $i < 296; $i++) {
      $insert->values([$now - ($i % 2 ? 7200 : 82800), 0]);
    }
    for ($i = 0; $i < 50; $i++) {
      $insert->values([$now - 90000, 0]);
    }
    $insert->execute();
    $this->assertSame(0, $store->lastHour()['all']);
    $this->assertSame(296, $store->lastDay()['all']);

    $this->assertSame(4, $sender->budget());
    $this->assertSame(4, $sender->run()['sent']);
    $this->assertSame(0, $sender->run()['sent'], 'The daily ceiling is reached.');
    $this->assertSame(8, $store->pendingCount(), 'The rest wait.');
    $this->assertGreaterThan(1440, $sender->minutes(8), 'The estimate says they wait a day.');

    $this->config('picc_notices.settings')->set('daily_ceiling', 2000)->save();
    $this->assertSame(8, $sender->run()['sent'], 'A higher limit lets them go.');
  }

  /**
   * A second run waits while one is sending.
   */
  public function testOneRunAtATime(): void {
    $camp = $this->createProgram('Camp');
    $session = $this->createSession($camp, 3, 7);
    $this->registerChild($this->createFamily('a@example.com'), $session);
    $this->message(['audience' => 'sessions', 'sessions' => [$session->id()]]);
    // Another process holding the lock: its own lock backend, its own ID.
    $lock = new \Drupal\Core\Lock\DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($lock->acquire('picc_notices_sender', 600));
    $result = $this->container->get('picc_notices.sender')->run();
    $this->assertTrue($result['locked']);
    $this->assertSame([], $this->mailer()->sent);
    $lock->release('picc_notices_sender');
    $this->assertSame(1, $this->container->get('picc_notices.sender')->run()['sent']);
  }

  /**
   * The hook counts every email the site sends, notices apart.
   */
  public function testMailLogHook(): void {
    $email = $this->createMock(\Drupal\symfony_mailer\EmailInterface::class);
    $email->method('getTag')->willReturnOnConsecutiveCalls('user.password_reset', 'picc_notices.notice');
    picc_notices_mailer_post_send($email);
    picc_notices_mailer_post_send($email);
    $this->assertSame(['all' => 2, 'notice' => 1], $this->container->get('picc_notices.store')->lastHour());
  }

  /**
   * Only the permission opens the notice pages.
   */
  public function testAccess(): void {
    $this->container->get('router.builder')->rebuild();
    $access = $this->container->get('access_manager');
    $coach = $this->createUser(['access content']);
    $sender = $this->createUser(['send program notices']);
    $program = $this->createProgram('Camp');
    foreach (['picc_notices.history' => [], 'picc_notices.welcome' => [], 'picc_notices.welcome_edit' => ['commerce_product' => $program->id()]] as $route => $parameters) {
      $this->assertFalse($access->checkNamedRoute($route, $parameters, $coach), "$route is closed to coaches.");
      $this->assertTrue($access->checkNamedRoute($route, $parameters, $sender), "$route is open to notice senders.");
    }
    $this->assertFalse($access->checkNamedRoute('picc_notices.settings', [], $sender), 'Only admins change the limits.');
  }

}
