<?php

namespace Drupal\picc_ext\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Gives the sign-up page a plain title: "Create an account".
 */
class RouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    if ($route = $collection->get('user.register')) {
      $route->setDefault('_title', 'Create an account');
    }
  }

}
