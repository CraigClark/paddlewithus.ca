<?php

namespace Drupal\Tests\daisyui_ext\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks phones get a 16:9 banner photo cropped around the focal point.
 */
#[Group('daisyui_ext')]
class HeroImageStyleConfigTest extends UnitTestCase {

  /**
   * Reads a config/sync file.
   */
  protected function config(string $name): array {
    return Yaml::decode(file_get_contents(dirname(__DIR__, 7) . "/config/sync/$name.yml"));
  }

  /**
   * The phone mapping and the fallback use 16:9 focal point styles.
   */
  public function testPhoneStyles(): void {
    foreach (['hero_phone_16x9_720' => [720, 405], 'hero_phone_16x9_1200' => [1200, 675]] as $name => [$width, $height]) {
      $effects = array_values($this->config("image.style.$name")['effects']);
      $this->assertSame('focal_point_scale_and_crop', $effects[0]['id'], $name);
      $this->assertSame($width, $effects[0]['data']['width'], $name);
      $this->assertSame($height, $effects[0]['data']['height'], $name);
      // The CSS shows the phone photo at 16:9, so the crop matches and the
      // browser doesn't trim the focal point off.
      $this->assertEqualsWithDelta(16 / 9, $width / $height, 0.01, $name);
      $this->assertSame('image_convert', $effects[1]['id'], $name);
    }
    $hero = $this->config('responsive_image.styles.hero');
    $this->assertSame('hero_phone_16x9_720', $hero['fallback_image_style']);
    $mappings = array_column($hero['image_style_mappings'], 'image_mapping', 'breakpoint_id');
    $this->assertSame(['hero_phone_16x9_720', 'hero_phone_16x9_1200'], $mappings['gcds.standard']['sizes_image_styles']);
    $this->assertSame(['hero_wide_1280', 'hero_wide_1920', 'hero_wide_2560'], $mappings['gcds.wide']['sizes_image_styles']);
  }

}
