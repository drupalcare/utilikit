<?php

declare(strict_types=1);

namespace Drupal\Tests\utilikit\Functional;

use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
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
