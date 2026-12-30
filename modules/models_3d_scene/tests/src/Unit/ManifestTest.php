<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_scene\Unit;

use Drupal\models_3d_scene\Manifest;
use PHPUnit\Framework\TestCase;

/**
 * Rejects settings that could substitute unreviewed data or break a view.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
final class ManifestTest extends TestCase {

  /**
   * Duplicate references, hidden geometry and invalid view settings fail.
   */
  public function testInvalidScenes(): void {
    $files = ['desk.obj' => 'a', 'chair.stl' => 'b'];
    $profiles = [
      'standard' => [],
      'special' => ['prepare' => static fn(array $scene, array $files) => $scene],
    ];
    $scene = Manifest::initial($files, $profiles);
    Manifest::validate($scene, $files, $profiles);
    $invalid = [
      ['profile' => 'unregistered'],
      ['profile' => 'special'],
      ['version' => 2],
      ['script' => 'custom.js'],
      ['parts' => [['file' => 'other.obj']]],
      ['parts' => [['file' => 'chair.stl']]],
      ['parts' => [['opacity' => 0], ['visible' => FALSE]]],
      ['parts' => [['position' => [INF, 1, 1]]]],
      ['parts' => [['scale' => -1]]],
      ['parts' => [['color' => 'rgb(0,0,0)']]],
      ['parts' => [['group' => ['invalid']]]],
      ['notes' => [['part' => 'other.obj', 'label' => 'A missing part']]],
      ['views' => [['label' => 'Outside', 'x' => 0, 'y' => 0, 'zoom' => 100, 'pan' => [0, 0]]]],
      ['controls' => ['notes' => 'false']],
    ];
    foreach ($invalid as $case) {
      try {
        Manifest::validate(array_replace_recursive($scene, $case), $files, $profiles);
        self::fail('Invalid scene accepted.');
      }
      catch (\RuntimeException $e) {
        self::assertNotEmpty($e->getMessage());
      }
    }
  }

  /**
   * Replacement checks use verified contents and track missing annotations.
   */
  public function testReplacement(): void {
    $note = ['part' => 'plate.obj', 'label' => 'Base'];
    $saved = [
      'files' => ['plate.obj' => 'a', 'post.obj' => 'b', 'rim.obj' => 'c'],
      'manifest' => ['notes' => [$note]],
    ];
    $incoming = [
      'files' => ['rim.obj' => 'c', 'lid.obj' => 'd', 'post.obj' => 'e'],
      'manifest' => ['notes' => []],
    ];
    $this->assertSame([
      'added' => ['lid.obj'],
      'removed' => ['plate.obj'],
      'changed' => ['post.obj'],
      'notes' => ['plate.obj — Base'],
    ], Manifest::compare($saved, $incoming));
    $this->assertSame([], array_filter(Manifest::compare($saved, $saved)));
  }

}
