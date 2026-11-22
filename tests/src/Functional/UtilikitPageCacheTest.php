<?php

declare(strict_types=1);

namespace Drupal\Tests\utilikit\Functional;

use Drupal\Component\Utility\UrlHelper;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the cacheability of the UtiliKit page attachments.
 *
 * @group utilikit
 * @group utilikit_functional
 */
#[Group('utilikit')]
#[Group('utilikit_functional')]
#[RunTestsInSeparateProcesses]
class UtilikitPageCacheTest extends UtilikitFunctionalTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'utilikit',
    'utilikit_help',
    'node',
    'user',
    'system',
    'page_cache',
    'dynamic_page_cache',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A published node every test can visit.
   *
   * @var \Drupal\node\NodeInterface
   */
  protected NodeInterface $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->drupalCreateContentType(['type' => 'article']);
    $this->node = $this->drupalCreateNode(['type' => 'article']);

    $anonymous = Role::load(RoleInterface::ANONYMOUS_ID);
    $this->assertNotNull($anonymous);
    $this->grantPermissions($anonymous, ['access content']);
  }

  /**
   * Tests that pages in the default inline mode are cacheable.
   */
  public function testInlinePageIsCacheable(): void {
    $this->config('utilikit.settings')
      ->set('rendering_mode', 'inline')
      ->save();

    $path = $this->node->toUrl()->toString();

    // Anonymous: no nonce reaches the settings. The page cache itself is not
    // asserted here because core's PageCache ignores max-age, so a HIT would
    // not prove the attachments are cacheable.
    $this->drupalGet($path);
    $this->assertArrayNotHasKey('cspNonce', $this->getDrupalSettings()['utilikit']);

    // Logged in: the dynamic page cache can store the response.
    $this->drupalLogin($this->drupalCreateUser(['access content']));
    $this->drupalGet($path);
    $this->drupalGet($path);
    $this->assertSession()->responseHeaderNotEquals('X-Drupal-Dynamic-Cache', 'UNCACHEABLE (poor cacheability)');
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');
    $this->assertArrayNotHasKey('cspNonce', $this->getDrupalSettings()['utilikit']);
  }

  /**
   * Tests that no session token is placed in the UtiliKit settings.
   */
  public function testNoTokenInSettings(): void {
    $path = $this->node->toUrl()->toString();
    $first = $this->drupalCreateUser([
      'access content',
      'use utilikit update button',
      'access utilikit documentation',
    ]);
    $second = $this->drupalCreateUser([
      'access content',
      'use utilikit update button',
      'access utilikit documentation',
    ]);
    $withoutButton = $this->drupalCreateUser(['access content']);

    foreach (['head', 'inline'] as $mode) {
      $this->config('utilikit.settings')
        ->set('rendering_mode', $mode)
        ->save();

      $this->drupalLogin($withoutButton);
      $this->drupalGet($path);
      $this->assertArrayNotHasKey('csrfToken', $this->getDrupalSettings()['utilikit'], "Mode $mode, user without the button.");
      $this->drupalLogout();

      // Two users with the same permissions get identical settings.
      $this->drupalLogin($first);
      $this->drupalGet($path);
      $firstSettings = $this->getDrupalSettings()['utilikit'];
      $this->assertArrayNotHasKey('csrfToken', $firstSettings, "Mode $mode, first user.");
      $this->drupalLogout();

      $this->drupalLogin($second);
      $this->drupalGet($path);
      $secondSettings = $this->getDrupalSettings()['utilikit'];
      $this->assertArrayNotHasKey('csrfToken', $secondSettings, "Mode $mode, second user.");
      $this->assertSame($firstSettings, $secondSettings, "Mode $mode, settings are the same for users with the same permissions.");

      // The help sub-module page builds its settings in its own helper.
      $this->drupalGet('/utilikit/help');
      $this->assertSession()->statusCodeEquals(200);
      $this->assertArrayNotHasKey('csrfToken', $this->getDrupalSettings()['utilikit'], "Mode $mode, help page.");
      $this->drupalLogout();
    }
  }

  /**
   * Tests that uid 1 developer settings are not served to other admins.
   */
  public function testSuperUserSettingsNotShared(): void {
    $this->config('utilikit.settings')
      ->set('rendering_mode', 'inline')
      ->set('dev_mode', TRUE)
      ->save();

    $path = $this->node->toUrl()->toString();

    // The uid 1 account gets the developer tools and primes the caches.
    $this->drupalLogin($this->rootUser);
    $this->drupalGet($path);
    $this->assertTrue($this->getDrupalSettings()['utilikit']['devMode']);
    $this->drupalLogout();

    // An administrator role user shares uid 1's permissions hash but must not
    // receive uid 1's developer settings or the debug library.
    $admin = $this->drupalCreateUser([], NULL, TRUE);
    $this->drupalLogin($admin);
    $this->drupalGet($path);
    $settings = $this->getDrupalSettings();
    $this->assertFalse($settings['utilikit']['devMode']);
    $this->assertSame('off', $settings['utilikit']['logLevel']);
    // Core compresses ajaxPageState libraries (AssetResolver), so uncompress
    // them before looking for the debug library.
    $libraries = explode(',', UrlHelper::uncompressQueryParameter($settings['ajaxPageState']['libraries'] ?? ''));
    $this->assertNotContains('utilikit/utilikit.debug', $libraries);
  }

}
