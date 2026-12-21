<?php

declare(strict_types=1);

namespace Drupal\Tests\utilikit\Kernel;

use Drupal\utilikit\Controller\UtilikitAjaxController;
use Drupal\utilikit\Service\UtilikitConstants;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests queued items cannot push the stored classes past the limit.
 *
 * Covers both readers of the CSS processor queue: the drain the AJAX
 * controller runs after an update request, and the cron queue worker, which
 * stores through UtilikitServiceProvider::updateCssAndFile().
 *
 * The limit is UtilikitConstants::MAX_CLASSES_WARNING_THRESHOLD (50,000), so
 * the stored set must be seeded with that many entries. The filler entries do
 * not start with "uk-", so the CSS generator drops them on its first check
 * and only the few real classes are turned into CSS. The stored-class limit
 * counts every stored entry, valid or not, so the filler still counts.
 *
 * @group utilikit
 */
#[Group('utilikit')]
#[RunTestsInSeparateProcesses]
class UtilikitClassLimitQueueTest extends UtilikitKernelTestBase {

  /**
   * Valid classes already stored before each test.
   */
  private const SEEDED_CLASSES = ['uk-pd--20', 'uk-mg--10'];

  /**
   * Valid classes, not yet stored, carried by the queued item.
   */
  private const QUEUED_CLASSES = ['uk-dp--flex', 'uk-jc--center'];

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
    $this->config('utilikit.settings')->set('rendering_mode', 'static')->save();
  }

  /**
   * Tests the controller drain stores nothing from an over-limit item.
   *
   * Reaches the refusal in UtilikitAjaxController::processQueuedUpdates()
   * through the public updateCss() entry: a request with no classes stores
   * nothing itself, then the finally block drains the queue.
   */
  public function testControllerDrainRefusesOverLimitItem(): void {
    // One below the limit: two new classes would make it limit + 1.
    $seed = $this->seedKnownClasses(UtilikitConstants::MAX_CLASSES_WARNING_THRESHOLD - 1);
    $this->queueItem(self::QUEUED_CLASSES);

    $this->callUpdateCss();

    $state = $this->container->get('state');
    $state->resetCache();
    $stored = $state->get(UtilikitConstants::STATE_KNOWN_CLASSES);
    $this->assertCount(count($seed), $stored, 'The stored class count did not grow.');
    $this->assertSame($seed, $stored, 'The stored class set is unchanged.');
    foreach (self::QUEUED_CLASSES as $class) {
      $this->assertNotContains($class, $stored);
    }

    // The refused item is deleted, so it is not retried forever.
    $queue = $this->container->get('queue')->get(UtilikitConstants::QUEUE_CSS_PROCESSOR);
    $this->assertSame(0, $queue->numberOfItems(), 'The refused item was removed from the queue.');

    // The drain regenerates CSS after processing any item, but only from the
    // stored set, so nothing from the refused item reaches the CSS or file.
    $css = (string) $state->get(UtilikitConstants::STATE_GENERATED_CSS, '');
    $this->assertStringContainsString('.uk-pd--20', $css);
    $this->assertRefusedClassesAbsent($css);
    // Static mode is set in setUp(), so the drain writes the file.
    $fileUri = UtilikitConstants::CSS_DIRECTORY . '/' . UtilikitConstants::CSS_FILENAME;
    $this->assertFileExists($fileUri, 'The drain wrote the static CSS file.');
    $fileCss = (string) file_get_contents($fileUri);
    $this->assertStringContainsString('.uk-pd--20', $fileCss);
    $this->assertRefusedClassesAbsent($fileCss);
  }

  /**
   * Tests the controller drain stores an item that lands exactly on the limit.
   *
   * The control for the refusal test: the same path with one less seeded
   * entry stores the item, which shows the refusal above comes from the limit
   * and not from the drain failing to run.
   */
  public function testControllerDrainStoresItemAtLimit(): void {
    $this->seedKnownClasses(UtilikitConstants::MAX_CLASSES_WARNING_THRESHOLD - 2);
    $this->queueItem(self::QUEUED_CLASSES);

    $this->callUpdateCss();

    $state = $this->container->get('state');
    $state->resetCache();
    $stored = $state->get(UtilikitConstants::STATE_KNOWN_CLASSES);
    $this->assertCount(UtilikitConstants::MAX_CLASSES_WARNING_THRESHOLD, $stored);
    foreach (self::QUEUED_CLASSES as $class) {
      $this->assertContains($class, $stored);
    }
    $queue = $this->container->get('queue')->get(UtilikitConstants::QUEUE_CSS_PROCESSOR);
    $this->assertSame(0, $queue->numberOfItems());
  }

  /**
   * Tests the cron worker stores nothing from an over-limit item.
   *
   * UtilikitCssProcessor::processItem() passes the item to
   * UtilikitServiceProvider::updateCssAndFile(), which refuses it.
   */
  public function testCronWorkerRefusesOverLimitItem(): void {
    $seed = $this->seedKnownClasses(UtilikitConstants::MAX_CLASSES_WARNING_THRESHOLD - 1);
    $state = $this->container->get('state');
    $state->set(UtilikitConstants::STATE_GENERATED_CSS, '/* seeded css */');
    $state->set(UtilikitConstants::STATE_CSS_TIMESTAMP, 12345);

    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance('utilikit_css_processor');
    // A refusal is logged, not thrown, so cron deletes the item.
    $worker->processItem(['classes' => self::QUEUED_CLASSES, 'timestamp' => 1]);

    $state->resetCache();
    $this->assertSame($seed, $state->get(UtilikitConstants::STATE_KNOWN_CLASSES), 'The stored class set is unchanged.');
    $this->assertSame('/* seeded css */', $state->get(UtilikitConstants::STATE_GENERATED_CSS), 'The CSS was not regenerated.');
    $this->assertSame(12345, $state->get(UtilikitConstants::STATE_CSS_TIMESTAMP), 'The CSS timestamp was not updated.');
  }

  /**
   * Tests updateCssAndFile() refuses an over-limit set and stores nothing.
   */
  public function testUpdateCssAndFileRefusesOverLimit(): void {
    $seed = $this->seedKnownClasses(UtilikitConstants::MAX_CLASSES_WARNING_THRESHOLD - 1);
    $state = $this->container->get('state');
    $state->set(UtilikitConstants::STATE_GENERATED_CSS, '/* seeded css */');

    $result = $this->container->get('utilikit.service_provider')->updateCssAndFile(self::QUEUED_CLASSES);

    $this->assertFalse($result);
    $state->resetCache();
    $this->assertSame($seed, $state->get(UtilikitConstants::STATE_KNOWN_CLASSES), 'The stored class set is unchanged.');
    $this->assertSame('/* seeded css */', $state->get(UtilikitConstants::STATE_GENERATED_CSS), 'The CSS was not regenerated.');
  }

  /**
   * Stores a known-class set of the given size.
   *
   * @param int $total
   *   The number of stored entries, real classes included.
   *
   * @return list<string>
   *   The stored set.
   */
  private function seedKnownClasses(int $total): array {
    $seed = self::SEEDED_CLASSES;
    for ($i = count($seed); $i < $total; $i++) {
      $seed[] = 'filler-' . $i;
    }
    $this->container->get('state')->set(UtilikitConstants::STATE_KNOWN_CLASSES, $seed);
    return $seed;
  }

  /**
   * Puts one item on the CSS processor queue.
   *
   * @param list<string> $classes
   *   The classes the item carries.
   */
  private function queueItem(array $classes): void {
    $this->container->get('queue')->get(UtilikitConstants::QUEUE_CSS_PROCESSOR)
      ->createItem(['classes' => $classes, 'timestamp' => 1]);
  }

  /**
   * Calls the update endpoint with an empty class list.
   */
  private function callUpdateCss(): void {
    $request = Request::create(
      '/utilikit/update-css',
      'POST',
      [],
      [],
      [],
      [
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        'CONTENT_TYPE' => 'application/json',
      ],
      '{"classes":[]}'
    );
    UtilikitAjaxController::create($this->container)->updateCss($request);
  }

  /**
   * Asserts no rule for a refused class appears in the given CSS.
   *
   * @param string $css
   *   The CSS to check.
   */
  private function assertRefusedClassesAbsent(string $css): void {
    foreach (self::QUEUED_CLASSES as $class) {
      $this->assertStringNotContainsString('.' . $class, $css);
    }
  }

}
