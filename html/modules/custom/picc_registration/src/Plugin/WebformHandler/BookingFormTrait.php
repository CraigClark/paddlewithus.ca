<?php

namespace Drupal\picc_registration\Plugin\WebformHandler;

use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/**
 * Shows what a family is booking, and stops a form that can't be sent.
 *
 * Used by both registration handlers. Before the form opens it checks what
 * the handler checks on submit: the session exists, registration has opened,
 * the session hasn't ended and it has places left. When one fails, the
 * family sees why, with a link back, before filling anything in. The
 * handlers keep their own checks on submit, because places can go between
 * opening the form and sending it.
 */
trait BookingFormTrait {

  /**
   * The variation bundle this form books.
   */
  abstract protected function bookingBundle(): string;

  /**
   * Adds the booking summary, or replaces the form with why it can't be sent.
   */
  protected function alterBookingForm(array &$form, FormStateInterface $form_state): void {
    // Each session has its own summary and places, so don't cache the form
    // across sessions or for long.
    $cache = CacheableMetadata::createFromRenderArray($form);
    $cache->addCacheContexts(['url.query_args:variation', 'user']);
    $cache->setCacheMaxAge(0);
    $cache->applyTo($form);

    $variation = $this->bookingVariation();
    if (!$variation) {
      $this->closeBookingForm($form, $this->t('We couldn’t find that session. Go back to the program page and choose a session.'));
      return;
    }

    $form['booking_summary'] = $this->bookingSummary($variation);

    try {
      $this->validateRegistrationOpen($variation);
      $this->validateSessionDate($variation);
    }
    catch (\Exception $e) {
      $this->closeBookingForm($form, $e->getMessage(), $variation);
      return;
    }

    $availability = \Drupal::service('picc_registration.session_availability');
    if ($availability->placesLeft($variation) === 0) {
      if ($availability->heldByAccount($variation, (int) \Drupal::currentUser()->id()) > 0) {
        $this->closeBookingForm($form, $this->t('Your cart holds the last place in this session. <a href=":cart">Check out</a> to keep it.', [':cart' => Url::fromRoute('commerce_cart.page')->toString()]), $variation);
        return;
      }
      $this->closeBookingForm($form, $this->bookingBundle() === 'swim_test_slot'
        ? $this->t('This swim test time is full. Go back and choose another time.')
        : $this->t('This session is full. Go back and choose another session.'), $variation);
    }
  }

  /**
   * The session named in the URL, if it's a published one this form books.
   */
  protected function bookingVariation(): ?ProductVariationInterface {
    $id = \Drupal::request()->query->get('variation');
    if (!is_scalar($id) || !ctype_digit((string) $id)) {
      return NULL;
    }
    $variation = \Drupal::entityTypeManager()->getStorage('commerce_product_variation')->load($id);
    if (!$variation instanceof ProductVariationInterface || $variation->bundle() !== $this->bookingBundle() || !$variation->isPublished() || !$variation->getProduct()) {
      return NULL;
    }
    return \Drupal::service('entity.repository')->getTranslationFromContext($variation);
  }

  /**
   * The "You're booking" box: program, session and price.
   */
  protected function bookingSummary(ProductVariationInterface $variation): array {
    $repository = \Drupal::service('entity.repository');
    $product = $repository->getTranslationFromContext($variation->getProduct());
    $program = $product->label();
    $session = $variation->label();
    // Session titles start with the program name. Don't say it twice.
    if (str_starts_with($session, $program)) {
      $session = ltrim(substr($session, strlen($program)), " ,");
    }

    $items = [];
    if ($session !== '') {
      $items[] = ['#markup' => $this->t('<strong>Session:</strong> @session', ['@session' => $session])];
    }
    $price = $variation->getPrice();
    if ($price && !$price->isZero()) {
      $formatted = \Drupal::service('commerce_price.currency_formatter')->format($price->getNumber(), $price->getCurrencyCode());
      $items[] = ['#markup' => $this->t('<strong>Price:</strong> @price per person', ['@price' => $formatted])];
    }

    return [
      '#type' => 'container',
      '#weight' => -100,
      '#attributes' => ['class' => ['picc-booking-summary']],
      'heading' => [
        '#type' => 'html_tag',
        '#tag' => 'h2',
        '#value' => $this->bookingBundle() === 'swim_test_slot'
          ? $this->t('You’re booking a swim test')
          : $this->t('You’re registering for @program', ['@program' => $program]),
      ],
      'details' => [
        '#theme' => 'item_list',
        '#items' => $items,
      ],
      'change' => [
        '#type' => 'link',
        '#title' => $this->t('Choose a different session'),
        '#url' => $product->toUrl(),
      ],
    ];
  }

  /**
   * Hides the form and its buttons, and says why.
   */
  protected function closeBookingForm(array &$form, $message, ?ProductVariationInterface $variation = NULL): void {
    foreach ($form['elements'] ?? [] as $key => $element) {
      if (is_array($element) && !str_starts_with((string) $key, '#')) {
        $form['elements'][$key]['#access'] = FALSE;
      }
    }
    $form['actions']['#access'] = FALSE;
    // The "Back to" link below goes to the same program page.
    unset($form['booking_summary']['change']);
    $form['booking_closed'] = [
      '#type' => 'container',
      '#weight' => -90,
      '#attributes' => ['class' => ['alert', 'alert-warning'], 'role' => 'status'],
      'message' => ['#type' => 'html_tag', '#tag' => 'p', '#value' => $message],
    ];
    if ($variation && $variation->getProduct()) {
      $form['booking_closed']['back'] = [
        '#type' => 'link',
        '#title' => $this->t('Back to @program', ['@program' => \Drupal::service('entity.repository')->getTranslationFromContext($variation->getProduct())->label()]),
        '#url' => $variation->getProduct()->toUrl(),
      ];
    }
  }

}
