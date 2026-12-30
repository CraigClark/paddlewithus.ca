<?php

namespace Drupal\picc_ext\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Plain titles: "Create an account" for sign-up, and the editor's
 * Embed Block dialog (the module says "Embed Block to Editor").
 */
class RouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    if ($route = $collection->get('user.register')) {
      $route->setDefault('_title', 'Create an account');
    }
    if ($route = $collection->get('ck5_block_embed.dialog')) {
      $defaults = $route->getDefaults();
      unset($defaults['_title_callback']);
      $defaults['_title'] = 'Insert cards or block';
      $route->setDefaults($defaults);
    }
  }

}
