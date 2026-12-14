<?php

namespace Drupal\picc_brevo\Plugin\Commerce\CheckoutPane;

use Drupal\commerce_checkout\Plugin\Commerce\CheckoutFlow\CheckoutFlowInterface;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutPane\CheckoutPaneBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\picc_brevo\NewsletterChoice;
use Drupal\picc_brevo\Suppression;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The "Send me club news" box at checkout.
 *
 * On the order information step, not review. On review, the Stripe payment
 * form stops the form submit and sends the browser to Stripe, so nothing
 * else on that step is ever saved. The review page shows the answer as a
 * summary with an Edit link.
 *
 * Unticked by default: a pre-ticked box isn't consent under CASL. The
 * answer and the exact wording are saved on the order. When the order is
 * placed, OrderPlacedSubscriber records the answer on the account and
 * queues a ticked box for Brevo.
 *
 * Hidden for people who already ticked it and haven't left since.
 *
 * @CommerceCheckoutPane(
 *   id = "picc_brevo_newsletter",
 *   label = @Translation("Club news"),
 *   default_step = "order_information",
 *   wrapper_element = "fieldset",
 * )
 */
class NewsletterOptIn extends CheckoutPaneBase {

  /**
   * The order data key.
   */
  const ORDER_DATA_KEY = 'picc_brevo_newsletter';

  /**
   * The account holders' answers.
   */
  protected NewsletterChoice $newsletterChoice;

  /**
   * The opt-out record.
   */
  protected Suppression $suppression;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition, ?CheckoutFlowInterface $checkout_flow = NULL) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition, $checkout_flow);
    $instance->newsletterChoice = $container->get('picc_brevo.newsletter_choice');
    $instance->suppression = $container->get('picc_brevo.suppression');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function isVisible() {
    $customer = $this->order->getCustomer();
    if (!$customer || $customer->isAnonymous()) {
      return FALSE;
    }
    $already = $this->newsletterChoice->get((int) $customer->id()) === NewsletterChoice::ACCEPTED
      && !$this->suppression->isSuppressed((string) $customer->getEmail());
    return !$already;
  }

  /**
   * The wording, as 2 sentences in the current language.
   *
   * @return string[]
   *   The offer, then how to leave.
   */
  protected function sentences(): array {
    return [
      (string) $this->t('Send me club news, updates and offers by email.'),
      (string) $this->t('You can unsubscribe at any time.'),
    ];
  }

  /**
   * The wording as plain text. Saved on the order as proof of consent.
   */
  protected function label(): string {
    return implode(' ', $this->sentences());
  }

  /**
   * {@inheritdoc}
   */
  public function buildPaneForm(array $pane_form, FormStateInterface $form_state, array &$complete_form) {
    $saved = $this->order->getData(self::ORDER_DATA_KEY);
    $pane_form['opt_in'] = [
      '#type' => 'checkbox',
      // The second sentence on its own line.
      '#title' => Markup::create(implode('<br>', array_map([Html::class, 'escape'], $this->sentences()))),
      '#default_value' => ($saved['choice'] ?? NULL) === NewsletterChoice::ACCEPTED,
      // Styled in the daisyui_ext theme: toggle beside a wrapping label.
      '#wrapper_attributes' => ['class' => ['picc-brevo-opt-in']],
    ];
    return $pane_form;
  }

  /**
   * {@inheritdoc}
   */
  public function buildPaneSummary() {
    $saved = $this->order->getData(self::ORDER_DATA_KEY);
    if (empty($saved['choice'])) {
      return [];
    }
    return [
      '#plain_text' => $saved['choice'] === NewsletterChoice::ACCEPTED
        ? $this->t('Yes, send me club news, updates and offers by email.')
        : $this->t('No club news by email.'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function submitPaneForm(array &$pane_form, FormStateInterface $form_state, array &$complete_form) {
    $ticked = (bool) $form_state->getValue(array_merge($pane_form['#parents'], ['opt_in']));
    $this->order->setData(self::ORDER_DATA_KEY, [
      'choice' => $ticked ? NewsletterChoice::ACCEPTED : NewsletterChoice::DECLINED,
      'text' => $this->label(),
      'langcode' => \Drupal::languageManager()->getCurrentLanguage()->getId(),
    ]);
  }

}
