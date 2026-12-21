<?php

declare(strict_types=1);

namespace Drupal\Tests\utilikit\Functional;

use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\utilikit\Service\UtilikitConstants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the UtilikitAjaxController access control and endpoints.
 *
 * The CSS update endpoint is exercised with JSON POST requests carrying
 * core's X-CSRF-Token header, as the update button sends them.
 *
 * @group utilikit
 * @group utilikit_functional
 *
 * @coversDefaultClass \Drupal\utilikit\Controller\UtilikitAjaxController
 */
#[CoversClass(\Drupal\utilikit\Controller\UtilikitAjaxController::class)]
#[Group('utilikit')]
#[Group('utilikit_functional')]
#[RunTestsInSeparateProcesses]
class UtilikitAjaxControllerTest extends UtilikitFunctionalTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'utilikit',
    'node',
    'field',
    'text',
    'user',
    'system',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Test user with appropriate permissions.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $webUser;

  /**
   * Test user without required permissions.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $unauthorizedUser;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->drupalCreateContentType(['type' => 'article']);

    $this->webUser = $this->drupalCreateUser([
      'access content',
      'create article content',
      'use utilikit update button',
    ]);

    $this->unauthorizedUser = $this->drupalCreateUser([
      'access content',
    ]);

    $this->config('utilikit.settings')
      ->set('rendering_mode', 'static')
      ->save();
  }

  /**
   * Tests updateCss endpoint denies access to unauthorized users.
   */
  public function testUpdateCssUnauthorized(): void {
    $this->drupalLogin($this->unauthorizedUser);
    $this->drupalPostJson('/utilikit/update-css', ['mode' => 'inline'], [
      'X-Requested-With' => 'XMLHttpRequest',
      'X-CSRF-Token' => $this->getSessionToken(),
    ]);
    $this->assertSame(403, $this->getLastJsonResponseStatusCode());
  }

  /**
   * Tests updateCss endpoint denies access to anonymous users.
   */
  public function testUpdateCssAnonymous(): void {
    $this->drupalPostJson('/utilikit/update-css', ['mode' => 'inline'], [
      'X-Requested-With' => 'XMLHttpRequest',
    ]);
    $this->assertSame(403, $this->getLastJsonResponseStatusCode());
  }

  /**
   * Tests updateCss requires a logged-in user even with the permission.
   *
   * The update button permission is not restricted, so a site may grant it
   * to the anonymous role; the endpoint must still require a login.
   */
  public function testUpdateCssAnonymousWithPermission(): void {
    $anonymous = Role::load(RoleInterface::ANONYMOUS_ID);
    $this->assertNotNull($anonymous);
    $this->grantPermissions($anonymous, ['use utilikit update button']);

    $this->drupalPostJson('/utilikit/update-css', ['mode' => 'inline'], [
      'X-Requested-With' => 'XMLHttpRequest',
    ]);
    $this->assertSame(403, $this->getLastJsonResponseStatusCode());
  }

  /**
   * Tests updateCss accepts a POST carrying core's X-CSRF-Token header.
   */
  public function testUpdateCssHeaderToken(): void {
    // The endpoint reads the rendering mode from the site setting only, so
    // the site is set to inline mode: the request then needs no classes and
    // the 200 below proves the token check alone.
    $this->config('utilikit.settings')
      ->set('rendering_mode', 'inline')
      ->save();

    $this->drupalLogin($this->webUser);

    // Valid header token from core's session token route: allowed.
    $this->drupalPostJson('/utilikit/update-css', ['mode' => 'inline'], [
      'X-Requested-With' => 'XMLHttpRequest',
      'X-CSRF-Token' => $this->getSessionToken(),
    ]);
    $this->assertSame(200, $this->getLastJsonResponseStatusCode());

    // No header token: denied.
    $this->drupalPostJson('/utilikit/update-css', ['mode' => 'inline'], [
      'X-Requested-With' => 'XMLHttpRequest',
    ]);
    $this->assertSame(403, $this->getLastJsonResponseStatusCode());

    // A wrong header token: denied.
    $this->drupalPostJson('/utilikit/update-css', ['mode' => 'inline'], [
      'X-Requested-With' => 'XMLHttpRequest',
      'X-CSRF-Token' => 'not-a-valid-token',
    ]);
    $this->assertSame(403, $this->getLastJsonResponseStatusCode());

    // A query string token alone is not enough without the header. The token
    // is generated outside the browser session, so this only proves the route
    // no longer reads ?token=; the 200 above proves the header path.
    $queryToken = $this->container->get('csrf_token')->get('utilikit/update-css');
    // Build the absolute URL with a query option so ?token= reaches the route
    // as a query string instead of being encoded into the path.
    $queryUrl = $this->buildUrl('/utilikit/update-css', [
      'query' => ['token' => $queryToken],
    ]);
    $this->drupalPostJson($queryUrl, ['mode' => 'inline'], [
      'X-Requested-With' => 'XMLHttpRequest',
    ]);
    $this->assertSame(403, $this->getLastJsonResponseStatusCode());

    // GET is not an allowed method.
    $this->drupalGet('/utilikit/update-css');
    $this->assertSession()->statusCodeEquals(405);
  }

  /**
   * Tests renderButton endpoint returns content for authorized users.
   */
  public function testRenderButtonSuccess(): void {
    $this->drupalLogin($this->webUser);
    $this->drupalGet('/utilikit/render-button');
    // In static mode, the button should render with 200 status.
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Tests renderButton returns 204 in inline mode (no button needed).
   */
  public function testRenderButtonInlineMode(): void {
    $this->config('utilikit.settings')
      ->set('rendering_mode', 'inline')
      ->save();

    $this->drupalLogin($this->webUser);
    $this->drupalGet('/utilikit/render-button');
    $this->assertSession()->statusCodeEquals(204);
  }

  /**
   * Tests renderButton endpoint denies access to unauthorized users.
   */
  public function testRenderButtonUnauthorized(): void {
    $this->drupalLogin($this->unauthorizedUser);
    $this->drupalGet('/utilikit/render-button');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests renderButton endpoint denies access to anonymous users.
   */
  public function testRenderButtonAnonymous(): void {
    $this->drupalGet('/utilikit/render-button');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Tests static mode stores only classes that pass validation.
   */
  public function testUpdateCssStaticModeStoresOnlyValidClasses(): void {
    $this->drupalLogin($this->webUser);

    $invalid = [
      'uk-zz--10',
      'uk-pd--10' . str_repeat('0', UtilikitConstants::MAX_CLASS_NAME_LENGTH),
      'not-utilikit',
    ];
    $this->drupalPostJson('/utilikit/update-css', [
      'mode' => 'static',
      'classes' => array_merge(['uk-pd--10'], $invalid),
    ], [
      'X-Requested-With' => 'XMLHttpRequest',
      'X-CSRF-Token' => $this->getSessionToken(),
    ]);
    $this->assertSame(200, $this->getLastJsonResponseStatusCode());

    $known = $this->getKnownClasses();
    $this->assertContains('uk-pd--10', $known);
    foreach ($invalid as $class) {
      $this->assertNotContains($class, $known);
    }
  }

  /**
   * Tests the request cannot choose a rendering mode the site does not use.
   */
  public function testUpdateCssIgnoresRequestedMode(): void {
    $this->config('utilikit.settings')
      ->set('rendering_mode', 'inline')
      ->save();
    $this->drupalLogin($this->webUser);

    $this->drupalPostJson('/utilikit/update-css', [
      'mode' => 'static',
      'classes' => ['uk-pd--10'],
    ], [
      'X-Requested-With' => 'XMLHttpRequest',
      'X-CSRF-Token' => $this->getSessionToken(),
    ]);
    $this->assertSame(200, $this->getLastJsonResponseStatusCode());

    // Inline mode stores nothing, whatever mode the request names.
    $this->assertSame([], $this->getKnownClasses());
  }

  /**
   * Tests queued items are validated again when the endpoint drains them.
   */
  public function testUpdateCssQueueDrainStoresOnlyValidClasses(): void {
    $this->container->get('queue')
      ->get(UtilikitConstants::QUEUE_CSS_PROCESSOR)
      ->createItem([
        'classes' => ['uk-mg--10', 'uk-zz--10', 'not-utilikit'],
        'timestamp' => 0,
      ]);

    $this->drupalLogin($this->webUser);
    $this->drupalPostJson('/utilikit/update-css', [
      'classes' => ['uk-pd--10'],
    ], [
      'X-Requested-With' => 'XMLHttpRequest',
      'X-CSRF-Token' => $this->getSessionToken(),
    ]);
    $this->assertSame(200, $this->getLastJsonResponseStatusCode());

    $known = $this->getKnownClasses();
    $this->assertContains('uk-mg--10', $known);
    $this->assertNotContains('uk-zz--10', $known);
    $this->assertNotContains('not-utilikit', $known);
  }

  /**
   * Tests a request that would pass the stored-class limit stores nothing.
   *
   * Covers both modes that store classes: static and head.
   */
  public function testUpdateCssRefusedPastStoredClassLimit(): void {
    $this->drupalLogin($this->webUser);

    foreach (['static', 'head'] as $mode) {
      $this->config('utilikit.settings')
        ->set('rendering_mode', $mode)
        ->save();

      // One below the limit: two new valid classes would take the stored
      // total one past it.
      $seed = [];
      for ($i = 0; $i < UtilikitConstants::MAX_CLASSES_WARNING_THRESHOLD - 1; $i++) {
        $seed[] = 'uk-pd--' . $i;
      }
      $this->container->get('state')->set(UtilikitConstants::STATE_KNOWN_CLASSES, $seed);

      $body = $this->drupalPostJson('/utilikit/update-css', [
        'classes' => ['uk-mg--1', 'uk-mg--2'],
      ], [
        'X-Requested-With' => 'XMLHttpRequest',
        'X-CSRF-Token' => $this->getSessionToken(),
      ]);

      $this->assertSame(400, $this->getLastJsonResponseStatusCode(), $mode);
      $decoded = json_decode((string) $body, TRUE);
      $this->assertIsArray($decoded, $mode);
      $this->assertSame('error', $decoded['status'] ?? NULL, $mode);

      $known = $this->getKnownClasses();
      $this->assertCount(UtilikitConstants::MAX_CLASSES_WARNING_THRESHOLD - 1, $known, $mode);
      $this->assertNotContains('uk-mg--1', $known, $mode);
      $this->assertNotContains('uk-mg--2', $known, $mode);
    }
  }

  /**
   * Reads the stored known classes, bypassing the state cache.
   *
   * @return array
   *   The known utility classes in state.
   */
  protected function getKnownClasses(): array {
    $state = $this->container->get('state');
    $state->resetCache();
    return $state->get(UtilikitConstants::STATE_KNOWN_CLASSES, []);
  }

  /**
   * Fetches a header token from core's session token route.
   *
   * @return string
   *   The token for the current browser session.
   */
  protected function getSessionToken(): string {
    $this->drupalGet('session/token');
    return $this->getSession()->getPage()->getContent();
  }

}
