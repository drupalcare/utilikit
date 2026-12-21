<?php

declare(strict_types=1);

namespace Drupal\Tests\utilikit\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\utilikit\Traits\UtilikitTestCleanupTrait;

/**
 * Base class for UtiliKit kernel tests.
 *
 * Provides automatic cleanup for kernel tests.
 */
abstract class UtilikitKernelTestBase extends KernelTestBase {
  use UtilikitTestCleanupTrait;

  /**
   * {@inheritdoc}
   */
  protected function assertPostConditions(): void {
    // Clean up before the parent shuts the kernel down. The shutdown
    // unregisters the public:// stream wrapper, so cleanup in tearDown() made
    // FileSystem::delete() raise "Unable to find the wrapper" warnings.
    // A failed test skips this method; nothing is left behind, because
    // KernelTestBase::tearDown() drops the test tables and public:// is a
    // fresh in-memory vfs root for each test.
    $this->cleanupUtilikitArtifacts();

    parent::assertPostConditions();
  }

}
