<?php

namespace Drupal\Tests\picc_notices\Kernel;

use Drupal\picc_notices\NoticeStore;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who gets a welcome email, when, and only once.
 */
#[Group('picc_notices')]
#[RunTestsInSeparateProcesses]
class WelcomeEmailTest extends NoticesKernelTestBase {

  /**
   * Families in a session starting within the window get 1 email each.
   */
  public function testWhoGetsIt(): void {
    $camp = $this->createProgram('Camp', TRUE, 7);
    $soon = $this->createSession($camp, 5, 9);
    $later = $this->createSession($camp, 20, 24);
    $started = $this->createSession($camp, 0, 4);

    $two_kids = $this->createFamily('two@example.com');
    $this->registerChild($two_kids, $soon, 2);
    $this->registerChild($this->createFamily('one@example.com'), $soon);
    $this->registerChild($this->createFamily('cancelled@example.com'), $soon, 1, 'canceled');
    $this->registerChild($this->createFamily('draft@example.com'), $soon, 1, 'draft');
    $this->registerChild($this->createFamily('blocked@example.com', 'en', FALSE), $soon);
    $this->registerChild($this->createFamily('later@example.com'), $later);
    $this->registerChild($this->createFamily('started@example.com'), $started);

    $sender = $this->container->get('picc_notices.sender');
    $this->assertSame(2, $sender->queueWelcomes(), 'Only the 2 completed, active families in the soon session.');
    $this->assertSame(0, $sender->queueWelcomes(), 'Running again adds nothing.');

    $result = $sender->run();
    $this->assertSame(2, $result['sent']);
    $to = array_column($this->mailer()->sent, 'to');
    sort($to);
    $this->assertSame(['one@example.com', 'two@example.com'], $to);

    // The family with 2 children gets 1 email naming both.
    $email = $this->mailer()->sent[array_search('two@example.com', array_column($this->mailer()->sent, 'to'))];
    $this->assertMatchesRegularExpression('/Welcome Participant #\d+ and Participant #\d+\./', $email['body']);
    $this->assertStringContainsString('Meet at Beach 2.', $email['body']);
    $this->assertStringStartsWith('Camp starts ', $email['subject']);

    // A late registrant is picked up next time. The others aren't sent again.
    $this->registerChild($this->createFamily('late@example.com'), $soon);
    $this->assertSame(1, $sender->queueWelcomes());
    $sender->run();
    $this->assertCount(3, $this->mailer()->sent);
    $this->assertSame('late@example.com', $this->mailer()->sent[2]['to']);
  }

  /**
   * A program with the welcome email off, or without text, sends nothing.
   */
  public function testOffOrEmpty(): void {
    $off = $this->createProgram('Off', FALSE);
    $this->registerChild($this->createFamily('a@example.com'), $this->createSession($off, 3, 5));
    $empty = $this->createProgram('Empty', TRUE);
    $empty->set('field_welcome_subject', '')->save();
    $this->registerChild($this->createFamily('b@example.com'), $this->createSession($empty, 3, 5));
    $this->assertSame(0, $this->container->get('picc_notices.sender')->queueWelcomes());
  }

  /**
   * Things that change after queueing stop the email at send time.
   */
  public function testCheckedAgainAtSendTime(): void {
    $camp = $this->createProgram('Camp', TRUE);
    $session = $this->createSession($camp, 3, 5);
    $order = $this->registerChild($this->createFamily('cancels@example.com'), $session);
    $this->registerChild($this->createFamily('stays@example.com'), $session);
    $sender = $this->container->get('picc_notices.sender');
    $this->assertSame(2, $sender->queueWelcomes());

    $order->set('state', 'canceled')->save();
    $result = $sender->run();
    $this->assertSame(1, $result['sent']);
    $this->assertSame(1, $result['skipped']);
    $this->assertSame([NoticeStore::SENT => 1, NoticeStore::SKIPPED => 1], $this->counts('welcome'));

    // Turning the welcome email off stops what's still waiting.
    $this->registerChild($this->createFamily('third@example.com'), $session);
    $sender->queueWelcomes();
    $camp->set('field_welcome_enabled', 0)->save();
    $this->assertSame(0, $sender->run()['sent']);
  }

  /**
   * French families get the French text, or English when there's none.
   */
  public function testLanguage(): void {
    $camp = $this->createProgram('Summer camp', TRUE);
    $session = $this->createSession($camp, 3, 5);
    $this->registerChild($this->createFamily('fr@example.com', 'fr'), $session);
    $this->registerChild($this->createFamily('en@example.com', 'en'), $session);
    $sender = $this->container->get('picc_notices.sender');
    $sender->queueWelcomes();
    $sender->run();
    $langcodes = array_column($this->mailer()->sent, 'langcode', 'to');
    $this->assertSame('en', $langcodes['fr@example.com'], 'No French translation: the French family gets English.');

    // With French text, the French family gets French.
    $this->container->get('module_installer')->install(['language']);
    \Drupal\language\Entity\ConfigurableLanguage::createFromLangcode('fr')->save();
    $camp = $this->reloadEntity($camp);
    $camp->addTranslation('fr', [
      'title' => "Camp d'été",
      'field_welcome_subject' => '{program} commence le {start_date}',
      'field_welcome_body' => [['value' => '<p>Bienvenue {children}.</p>', 'format' => 'basic_html']],
    ])->save();
    $texts = $sender->welcomeTexts($this->reloadEntity($camp));
    $email = $sender->compose($texts, ['mail' => 'fr@example.com', 'langcode' => 'fr', 'sessions' => [$session->id() => ['Léa', 'Noah']]], [$session]);
    $this->assertSame('fr', $email['langcode']);
    $this->assertStringStartsWith("Camp d'été commence le ", $email['subject']);
    $this->assertStringContainsString('Bienvenue Léa et Noah.', $email['body']);
  }

  /**
   * A send that dies halfway is marked failed, never sent twice.
   */
  public function testStuckAndFailed(): void {
    $camp = $this->createProgram('Camp', TRUE);
    $session = $this->createSession($camp, 3, 5);
    $this->registerChild($this->createFamily('a@example.com'), $session);
    $this->registerChild($this->createFamily('b@example.com'), $session);
    $sender = $this->container->get('picc_notices.sender');
    $store = $this->container->get('picc_notices.store');
    $sender->queueWelcomes();
    $rows = $store->pending(10);
    $this->assertTrue($store->claim((int) $rows[0]['rid']));
    $this->assertFalse($store->claim((int) $rows[0]['rid']), 'A second run can\'t claim it.');
    \Drupal::database()->update('picc_notices_recipient')->fields(['sent' => time() - 7200])->condition('rid', $rows[0]['rid'])->execute();

    $this->mailer()->fail = TRUE;
    $result = $sender->run();
    $this->assertSame(1, $result['failed']);
    $this->assertSame([NoticeStore::FAILED => 2], $this->counts('welcome'), 'The stuck one and the failed one.');
    $this->assertSame(0, $sender->queueWelcomes(), 'Failed ones are not queued again.');
  }

}
