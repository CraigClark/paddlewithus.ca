<?php

namespace Drupal\Tests\picc_ext\Unit;

use Drupal\Core\Cache\Cache;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\picc_discount\SaleManager;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\views\ViewExecutable;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks the programs "on sale" block changes when a sale starts or ends.
 */
#[Group('picc_ext')]
class SaleBlockCacheTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/picc_ext.module';
    $term = $this->createMock(TermInterface::class);
    $term->method('getCacheTags')->willReturn(['taxonomy_term:119']);
    $term->method('getCacheContexts')->willReturn([]);
    $term->method('getCacheMaxAge')->willReturn(Cache::PERMANENT);
    $sales = $this->createMock(SaleManager::class);
    $sales->method('getActiveSaleTermIds')->willReturn([119 => 119]);
    $sales->method('secondsUntilSaleEnd')->willReturn(3600);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->with([119 => 119])->willReturn([119 => $term]);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->with('taxonomy_term')->willReturn($storage);
    $container = new ContainerBuilder();
    $container->set('picc_discount.sale_manager', $sales);
    $container->set('entity_type.manager', $manager);
    \Drupal::setContainer($container);
  }

  /**
   * Tags for sale terms and variations, max-age until the sale ends.
   */
  public function testCacheability(): void {
    $cacheability = picc_ext_sale_block_cacheability();
    $this->assertEqualsCanonicalizing(['taxonomy_term_list:sale_type', 'commerce_product_variation_list', 'taxonomy_term:119'], $cacheability->getCacheTags());
    $this->assertSame(3600, $cacheability->getCacheMaxAge());
  }

  /**
   * Only block_sale gets them, added to what the view already has.
   */
  public function testPreRender(): void {
    $view = $this->createMock(ViewExecutable::class);
    $view->method('id')->willReturn('programs');
    $view->current_display = 'block_sale';
    $view->element = ['#cache' => ['tags' => ['config:views.view.programs']]];
    picc_ext_views_pre_render($view);
    $this->assertContains('config:views.view.programs', $view->element['#cache']['tags']);
    $this->assertContains('taxonomy_term:119', $view->element['#cache']['tags']);
    $this->assertContains('taxonomy_term_list:sale_type', $view->element['#cache']['tags']);
    $this->assertSame(3600, $view->element['#cache']['max-age']);

    $view->current_display = 'block_camps';
    $view->element = ['#cache' => ['tags' => []]];
    picc_ext_views_pre_render($view);
    $this->assertSame([], $view->element['#cache']['tags']);
  }

}
