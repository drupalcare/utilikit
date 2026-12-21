<?php

declare(strict_types=1);

namespace Drupal\Tests\utilikit\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\utilikit\Service\UtilikitConstants;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the post update that removes invalid stored utility classes.
 *
 * @group utilikit
 */
#[Group('utilikit')]
#[RunTestsInSeparateProcesses]
class UtilikitPostUpdateKnownClassesTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'utilikit',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['utilikit']);
    // loadInclude() builds "<name>.<type>", so this loads
    // utilikit.post_update.php. It returns FALSE when the file is missing.
    $loaded = $this->container->get('module_handler')->loadInclude('utilikit', 'php', 'utilikit.post_update');
    $this->assertNotFalse($loaded, 'utilikit.post_update.php was loaded.');
    $this->assertTrue(function_exists('utilikit_post_update_remove_invalid_known_classes'));
  }

  /**
   * Tests only valid classes remain, and a second run changes nothing.
   */
  public function testInvalidClassesRemoved(): void {
    $valid = ['uk-pd--10', 'uk-mg--20', 'uk-md-pd--5'];
    $junk = [
      'not-utilikit',
      'uk-zz--10',
      'uk-pd--10' . str_repeat('0', UtilikitConstants::MAX_CLASS_NAME_LENGTH),
      'uk-pd--<script>',
      42,
    ];
    $state = $this->container->get('state');
    $state->set(UtilikitConstants::STATE_KNOWN_CLASSES, array_merge($valid, $junk));

    utilikit_post_update_remove_invalid_known_classes();

    $state->resetCache();
    $stored = $state->get(UtilikitConstants::STATE_KNOWN_CLASSES);
    $this->assertEqualsCanonicalizing($valid, $stored);

    // Running it again leaves the cleaned set as it is.
    utilikit_post_update_remove_invalid_known_classes();
    $state->resetCache();
    $this->assertEqualsCanonicalizing($valid, $state->get(UtilikitConstants::STATE_KNOWN_CLASSES));
  }

  /**
   * Tests a site with no stored classes is left without the state key.
   */
  public function testNoStoredClasses(): void {
    $state = $this->container->get('state');
    $state->delete(UtilikitConstants::STATE_KNOWN_CLASSES);

    utilikit_post_update_remove_invalid_known_classes();

    $state->resetCache();
    $this->assertNull($state->get(UtilikitConstants::STATE_KNOWN_CLASSES));
  }

}
