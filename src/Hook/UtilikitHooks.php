<?php

namespace Drupal\utilikit\Hook;

use Drupal\Core\Asset\AttachedAssetsInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\node\NodeInterface;
use Drupal\utilikit\Service\UtilikitConstants;
use Drupal\utilikit\Service\UtilikitRules;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Hook implementations for utilikit.
 */
class UtilikitHooks {
  use StringTranslationTrait;

  /**
   * Implements hook_help().
   *
   * Provides help information for the UtiliKit module by rendering the
   * README.md file when accessed through the help system.
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name === 'help.page.utilikit') {
      return self::renderReadme();
    }
    return NULL;
  }

  /**
   * Implements hook_page_attachments().
   *
   * Attaches UtiliKit libraries, settings, and CSS to pages based on the
   * current configuration and scope settings. Handles both static and inline
   * rendering modes, attaches appropriate JavaScript libraries, and sets up
   * drupalSettings for client-side functionality.
   *
   * The function performs several key operations:
   * - Validates scope and applies UtiliKit only where configured
   * - Handles static CSS file generation and linking
   * - Configures JavaScript settings for client-side utilities
   * - Attaches development and debugging libraries when enabled
   * - Sets up cache contexts and tags for proper invalidation
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    if (!\Drupal::config('utilikit.settings')->get('rendering_mode')) {
      return;
    }
    $config = \Drupal::config('utilikit.settings');
    $settings = [
      'scope_global' => (bool) $config->get('scope_global'),
      'disable_admin' => (bool) $config->get('disable_admin'),
      'scope_content_types' => (bool) $config->get('scope_content_types'),
      'enabled_content_types' => $config->get('enabled_content_types') ?? [],
    ];
    if (!$this->shouldApply($settings)) {
      return;
    }
    $activeBreakpoints = array_keys(array_filter($config->get('active_breakpoints') ?? UtilikitConstants::DEFAULT_BREAKPOINTS));
    $rendering_mode = $config->get('rendering_mode') ?? 'inline';
    if ($rendering_mode === 'static') {
      $fileManager = \Drupal::service('utilikit.file_manager');
      $fileManager->ensureStaticCssFile();
      $css_url = $fileManager->getStaticCssUrl();
      if (!$css_url) {
        \Drupal::logger('utilikit')->warning('Static CSS file not found. Falling back to inline mode.');
        $rendering_mode = 'inline';
        // Error state: do not cache the fallback, so the next request retries.
        $attachments['#cache']['max-age'] = 0;
      }
    }
    elseif ($rendering_mode === 'head') {
      $stateManager = \Drupal::service('utilikit.state_manager');
      $knownClasses = $stateManager->getKnownClasses();
      if (!empty($knownClasses)) {
        $css = $stateManager->getGeneratedCss();
        if (empty($css)) {
          $cssGenerator = \Drupal::service('utilikit.css_generator');
          $css = $cssGenerator->generateCssFromClasses($knownClasses);
          $stateManager->setGeneratedCss($css);
        }
        if (!empty($css)) {
          // Apply optimization if enabled (same as static mode)
          if ($config->get('optimize_css')) {
            $fileManager = \Drupal::service('utilikit.file_manager');
            $css = $fileManager->minifyCss($css);
          }
          $attachments['#attached']['html_head'][] = [
            [
              '#type' => 'html_tag',
              '#tag' => 'style',
              '#value' => $css,
              '#attributes' => [
                'id' => 'utilikit-head-mode',
              ],
              '#weight' => 900,
            ],
            'utilikit_head_css',
          ];
        }
      }
    }
    $stateManager = \Drupal::service('utilikit.state_manager');
    // Developer tools (devMode, adminPreview, showPageErrors, logLevel) are
    // restricted to the admin user (uid 1) only. The user.is_super_user cache
    // context below varies on exactly this check.
    $isAdmin = (int) \Drupal::currentUser()->id() === 1;
    $attachments['#attached']['drupalSettings']['utilikit'] = [
      'devMode' => $isAdmin && (bool) $config->get('dev_mode'),
      'showPageErrors' => $isAdmin && (bool) $config->get('show_page_errors'),
      'enableTransitions' => (bool) $config->get('enable_transitions'),
      'debounce' => (int) ($config->get('debounce') ?? 50),
      'logLevel' => $isAdmin ? $config->get('log_level') ?? 'warnings' : 'off',
      'adminPreview' => $isAdmin && (bool) $config->get('admin_preview'),
      'activeBreakpoints' => $activeBreakpoints,
      'renderingMode' => $rendering_mode,
      'cssTimestamp' => $stateManager->getCssTimestamp(),
      'breakpoints' => UtilikitConstants::BREAKPOINT_VALUES,
    ];
    if ($rendering_mode === 'static') {
      // Ensure the static CSS file exists.
      $fileManager = \Drupal::service('utilikit.file_manager');
      $fileManager->ensureStaticCssFile();
      // Attach the static mode JS library.
      $attachments['#attached']['library'][] = 'utilikit/utilikit.static';
      // Attach the generated CSS via library (weight 999 ensures it loads
      // last). The actual file URL is injected via hook_library_info_alter().
      $attachments['#attached']['library'][] = 'utilikit/utilikit.static.css';
    }
    elseif ($rendering_mode === 'head') {
      $attachments['#attached']['library'][] = 'utilikit/utilikit.static';
    }
    else {
      $attachments['#attached']['library'][] = 'utilikit/utilikit.engine';
    }
    if ($isAdmin && $config->get('show_page_errors')) {
      $attachments['#attached']['library'][] = 'utilikit/utilikit.engine.message';
    }
    if ($isAdmin && $config->get('dev_mode')) {
      $attachments['#attached']['library'][] = 'utilikit/utilikit.debug';
    }
    if (\Drupal::currentUser()->hasPermission('use utilikit update button') && in_array($rendering_mode, [
      'static',
      'head',
    ], TRUE)) {
      $attachments['#attached']['library'][] = 'utilikit/utilikit.update.button';
      $attachments['#attached']['drupalSettings']['utilikit']['updateButton'] = [
        'enabled' => TRUE,
        'autoUpdate' => [
          'node' => (bool) $config->get('update_on_node_save'),
          'block' => (bool) $config->get('update_on_block_save'),
          'paragraph' => (bool) $config->get('update_on_paragraph_save'),
        ],
      ];
    }
    // Add cache metadata based on rendering mode.
    $attachments['#cache']['tags'][] = UtilikitConstants::CACHE_TAG_CONFIG;
    $attachments['#cache']['tags'][] = UtilikitConstants::CACHE_TAG_CSS;
    $attachments['#cache']['contexts'][] = 'user.permissions';
    $attachments['#cache']['contexts'][] = 'route';
    // Core gives uid 1 and admin-role users the same permissions hash, so
    // user.permissions alone does not separate the uid 1 developer tools.
    $attachments['#cache']['contexts'][] = 'user.is_super_user';
    $attachments['#cache']['tags'][] = 'utilikit:mode:' . $rendering_mode;
    // Nothing above depends on the session, so every mode, inline included,
    // is cacheable. The theme tag is added in all modes so one tag set is
    // invalidated together with the others.
    $attachments['#cache']['tags'][] = UtilikitConstants::CACHE_TAG_THEME;
  }

  /**
   * Implements hook_entity_presave().
   *
   * Automatically scans entities for utility classes and updates CSS when
   * auto-update is enabled for the entity type. Handles both static and
   * inline rendering modes with appropriate locking for static mode to
   * prevent concurrent CSS file operations.
   *
   * For static mode, uses a lock-and-queue system to handle concurrent
   * updates gracefully. If a lock cannot be acquired, the update is queued
   * for later processing to avoid blocking entity saves.
   */
  #[Hook('entity_presave')]
  public function entityPresave(EntityInterface $entity): void {
    $config = \Drupal::config('utilikit.settings');
    $entity_type = $entity->getEntityTypeId();
    if (!isset(UtilikitConstants::AUTO_UPDATE_ENTITY_TYPES[$entity_type])) {
      return;
    }
    $setting_key = UtilikitConstants::AUTO_UPDATE_ENTITY_TYPES[$entity_type];
    $auto_update_enabled = (bool) $config->get($setting_key);
    if (!$auto_update_enabled) {
      return;
    }
    if (!$entity instanceof FieldableEntityInterface) {
      return;
    }
    $serviceProvider = \Drupal::service('utilikit.service_provider');
    $classes = $serviceProvider->getContentScanner()->scanEntity($entity);
    if (empty($classes)) {
      return;
    }
    $mode = $config->get('rendering_mode') ?? 'inline';
    if (in_array($mode, [
      'static',
      'head',
    ], TRUE)) {
      $lock = \Drupal::lock();
      $locked = $lock->acquire(UtilikitConstants::LOCK_CSS_UPDATE, UtilikitConstants::CSS_UPDATE_LOCK_WAIT);
      if (!$locked) {
        $queue = \Drupal::queue(UtilikitConstants::QUEUE_CSS_PROCESSOR);
        $queue->createItem([
          'classes' => $classes,
          'entity_type' => $entity->getEntityTypeId(),
          'entity_id' => $entity->id(),
          'timestamp' => time(),
        ]);
        \Drupal::messenger()->addWarning($this->t('UtiliKit CSS update is in progress. Your content was saved, but styles will be updated shortly.'));
        return;
      }
      try {
        $this->updateClasses($classes, TRUE);
      }
      finally {
        $lock->release(UtilikitConstants::LOCK_CSS_UPDATE);
      }
    }
    else {
      $this->updateClasses($classes, TRUE);
    }
  }

  /**
   * Implements hook_theme().
   *
   * Defines theme templates provided by the UtiliKit module.
   */
  #[Hook('theme')]
  public function theme() {
    return [
      'utilikit_update_button' => [
        'variables' => [],
        'template' => 'utilikit-update-button',
      ],
    ];
  }

  /**
   * Implements hook_utilikit_cleanup_entity_types_alter().
   *
   * Allows other modules to alter the list of entity types that should be
   * processed during cleanup operations. This is primarily used for
   * excluding specific entity types from automatic scanning and processing.
   *
   *   Array of entity type machine names to be processed during cleanup.
   *   Modules can add or remove entity types by modifying this array.
   */
  #[Hook('utilikit_cleanup_entity_types_alter')]
  public function utilikitCleanupEntityTypesAlter(&$entity_types) {
  }

  /**
   * Implements hook_library_info_alter().
   *
   * Replaces the placeholder CSS file in the static-css library with the
   * actual generated CSS file URL. This enables dynamic CSS file attachment
   * while maintaining proper Drupal library integration and cache handling.
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, string $extension): void {
    if ($extension !== 'utilikit') {
      return;
    }
    // Only alter for static mode.
    $config = \Drupal::config('utilikit.settings');
    $rendering_mode = $config->get('rendering_mode') ?? 'inline';
    if ($rendering_mode !== 'static') {
      return;
    }
    // Get the generated CSS file URL.
    $fileManager = \Drupal::service('utilikit.file_manager');
    $css_url = $fileManager->getStaticCssUrl();
    if (!$css_url) {
      return;
    }
    // Replace placeholder with actual generated file.
    if (isset($libraries['utilikit.static.css']['css']['theme'])) {
      unset($libraries['utilikit.static.css']['css']['theme']['css/utilikit-static-placeholder.css']);
      // No weight here: a library CSS weight is deprecated in Drupal 11.5
      // (https://www.drupal.org/node/3467489); cssAlter() sets the order.
      $libraries['utilikit.static.css']['css']['theme'][$css_url] = [
        'preprocess' => TRUE,
      ];
    }
  }

  /**
   * Implements hook_css_alter().
   *
   * Ensures the UtiliKit static CSS file has proper weight and group settings
   * so it loads last and overrides any other styles on the page.
   */
  #[Hook('css_alter')]
  public function cssAlter(array &$css): void {
    // Only alter for static mode.
    $config = \Drupal::config('utilikit.settings');
    $rendering_mode = $config->get('rendering_mode') ?? 'inline';
    if ($rendering_mode !== 'static') {
      return;
    }
    // Find and update UtiliKit static CSS entry.
    foreach ($css as $key => $item) {
      if (isset($item['data']) && str_contains($item['data'], 'utilikit') && str_contains($item['data'], 'utilikit-static-style.css')) {
        $css[$key]['group'] = CSS_AGGREGATE_THEME;
        $css[$key]['weight'] = 999;
        break;
      }
    }
  }

  /**
   * Implements hook_cache_flush().
   *
   * Regenerates the static CSS file during cache rebuilds to ensure
   * the CSS is always current after cache operations.
   */
  #[Hook('cache_flush')]
  public function cacheFlush(): void {
    $config = \Drupal::config('utilikit.settings');
    $rendering_mode = $config->get('rendering_mode') ?? 'inline';
    // Only regenerate for static and head modes.
    if (!in_array($rendering_mode, [
      'static',
      'head',
    ], TRUE)) {
      return;
    }
    if (\Drupal::hasService('utilikit.service_provider')) {
      \Drupal::service('utilikit.service_provider')->regenerateStaticCss();
    }
  }

  /**
   * Renders README.md for the help system.
   *
   * Attempts to render the module's README.md file using the Markdown filter
   * if available, otherwise falls back to plain text display with HTML
   * escaping for security. Also used by the help, examples, playground and
   * test sub-modules.
   *
   * @return string
   *   The rendered content of README.md, either as processed Markdown or
   *   as escaped HTML in a <pre> tag.
   */
  public static function renderReadme(): string {
    $readme_path = dirname(__DIR__, 2) . '/README.md';
    $text = file_get_contents($readme_path);

    if ($text === FALSE) {
      // Cast: t() returns TranslatableMarkup, and this method declares string.
      return (string) t('README.md file not found.');
    }

    if (!\Drupal::moduleHandler()->moduleExists('markdown')) {
      return '<pre>' . htmlspecialchars($text) . '</pre>';
    }

    // Use the Markdown filter to render the README.
    $filter_manager = \Drupal::service('plugin.manager.filter');
    $settings = \Drupal::config('markdown.settings')->getRawData();
    $filter = $filter_manager->createInstance('markdown', ['settings' => $settings]);
    return $filter->process($text, 'en')->getProcessedText();
  }

  /**
   * Builds the drupalSettings array for UtiliKit sub-module pages.
   *
   * Centralizes the common drupalSettings configuration that all sub-modules
   * (help, examples, playground, test) need when forcing inline mode. This
   * eliminates duplication of settings, breakpoints, and library attachment
   * logic across the sub-module hook classes.
   *
   * @param array<string, mixed> $attachments
   *   The page attachments array, passed by reference.
   * @param string $submodule_library
   *   The sub-module's own library to attach (e.g., 'utilikit_help/help').
   */
  public static function attachInlineSettings(array &$attachments, string $submodule_library): void {
    $config = \Drupal::config('utilikit.settings');

    // Developer tools (devMode, adminPreview, showPageErrors, logLevel) are
    // restricted to the admin user (uid 1) only.
    $isAdmin = (int) \Drupal::currentUser()->id() === 1;

    $attachments['#attached']['drupalSettings']['utilikit'] = [
      'devMode' => $isAdmin && (bool) $config->get('dev_mode'),
      'showPageErrors' => $isAdmin && (bool) $config->get('show_page_errors'),
      'enableTransitions' => (bool) $config->get('enable_transitions'),
      'debounce' => (int) ($config->get('debounce') ?? 50),
      'logLevel' => $isAdmin ? ($config->get('log_level') ?? 'warnings') : 'off',
      'adminPreview' => $isAdmin && (bool) $config->get('admin_preview'),
      'activeBreakpoints' => array_keys(UtilikitConstants::DEFAULT_BREAKPOINTS),
      'renderingMode' => 'inline',
      'breakpoints' => UtilikitConstants::BREAKPOINT_VALUES,
    ];

    // Always attach inline engine for sub-module pages.
    $attachments['#attached']['library'][] = 'utilikit/utilikit.engine';
    $attachments['#attached']['library'][] = $submodule_library;

    if ($isAdmin && $config->get('show_page_errors')) {
      $attachments['#attached']['library'][] = 'utilikit/utilikit.engine.message';
    }

    if ($isAdmin && $config->get('dev_mode')) {
      $attachments['#attached']['library'][] = 'utilikit/utilikit.debug';
    }

    // The settings above read configuration and the uid 1 check, so they vary
    // by the super user context and are invalidated with the settings config.
    $attachments['#cache']['tags'][] = UtilikitConstants::CACHE_TAG_CONFIG;
    $attachments['#cache']['contexts'][] = 'user.is_super_user';
  }

  /**
   * Implements hook_js_settings_alter().
   *
   * Publishes the rule definitions to JavaScript, from the one place they are
   * declared.
   *
   * WHY THIS HOOK AND NOT THE FIVE ATTACH POINTS. `drupalSettings.utilikit` is
   * built in five separate places: pageAttachments() and the four submodules
   * through attachInlineSettings(). Adding the rules to each would be five
   * copies of one decision and a sixth waiting to be forgotten by the next
   * submodule. This hook runs wherever those settings already exist, so the
   * rules travel with them and cannot be left behind.
   *
   * WHY IT IS GUARDED ON `utilikit` BEING PRESENT. The rules are ~50 entries;
   * putting them on pages that have no UtiliKit engine would be payload for
   * nothing. The guard means they appear exactly where the engine does.
   *
   * MEASURED 2026-09-05, and this is the reason the hook exists at all: the
   * same fifty rules were declared three times, once in PHP and twice in
   * JavaScript, and had already drifted. Four sizing rules carried `allowAuto`
   * in JavaScript and not in PHP, so `uk-wd--auto` rendered in inline mode and
   * produced NO CSS in static and head mode. A second copy of a fact is not
   * untidiness; it is the bug, waiting.
   *
   * @phpstan-param array<string, mixed> $settings
   */
  #[Hook('js_settings_alter')]
  public function jsSettingsAlter(array &$settings, AttachedAssetsInterface $assets): void {
    if (!isset($settings['utilikit']) || !is_array($settings['utilikit'])) {
      return;
    }

    $settings['utilikit']['rules'] = UtilikitRules::getRules();
    // The keyword lists travel with the rules for the same reason: they were a
    // second implementation of one rule. PHP had no list at all and emitted any
    // word it was given; JavaScript had the list and rejected the same class.
    $settings['utilikit']['keywords'] = UtilikitRules::getAllowedKeywords();
  }

  /**
   * Determines whether UtiliKit should be applied to the current page.
   *
   * Evaluates scope configuration settings to determine if UtiliKit should
   * be active on the current page. Handles global scope, admin route
   * exclusions, content type restrictions, and special module routes.
   *
   * @param array<string, mixed> $config
   *   Configuration array containing:
   *   - 'scope_global': Whether global scope is enabled
   *   - 'disable_admin': Whether to disable on admin routes
   *   - 'scope_content_types': Whether content type scoping is enabled
   *   - 'enabled_content_types': Array of enabled content type machine names.
   *
   * @return bool
   *   TRUE if UtiliKit should be applied to the current page, FALSE otherwise.
   */
  public function shouldApply(array $config): bool {
    $route_name = \Drupal::routeMatch()->getRouteName();
    $utilikit_submodule_routes = [
      'utilikit_playground.page',
      'utilikit_examples.page',
      'utilikit_test.suite',
    ];

    if (in_array($route_name, $utilikit_submodule_routes, TRUE)) {
      return FALSE;
    }

    if ($config['scope_global']) {
      if ($config['disable_admin'] && \Drupal::service('router.admin_context')->isAdminRoute()) {
        return FALSE;
      }
      return TRUE;
    }

    if ($config['scope_content_types']) {
      $route_match = \Drupal::routeMatch();
      $node = $route_match->getParameter('node');

      if ($node instanceof NodeInterface) {
        $enabled_types = $config['enabled_content_types'] ?? [];
        return in_array($node->bundle(), $enabled_types, TRUE);
      }
    }

    return FALSE;
  }

  /**
   * Cleans up static CSS files and clears all related caches.
   *
   * Removes all UtiliKit static CSS files from the file system and clears all
   * caches to ensure a clean state. Used during mode switches and
   * troubleshooting operations.
   */
  public function cleanupStaticFiles(): void {
    \Drupal::service('utilikit.file_manager')->cleanupStaticFiles();
    \Drupal::service('utilikit.cache_manager')->clearAllCaches();
  }

  /**
   * Invalidates CSS-related caches without affecting other cache types.
   *
   * Targeted cache invalidation that clears only CSS-related caches, leaving
   * other caches intact for better performance during CSS updates.
   */
  public function invalidateCaches(): void {
    \Drupal::service('utilikit.cache_manager')->clearCssCaches();
  }

  /**
   * Updates UtiliKit CSS with new utility classes.
   *
   * Central method for processing utility classes and updating the CSS
   * generation. Includes logic to prevent recursive calls when invoked
   * from entity presave operations.
   *
   * @param list<string> $classes
   *   Array of utility class names to process and add to the CSS.
   * @param bool $force
   *   If TRUE, bypasses the recursive call check. Defaults to FALSE.
   */
  public function updateClasses(array $classes, bool $force = FALSE): void {
    if (!$force) {
      $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
      foreach ($backtrace as $call) {
        // The presave implementation is a method of this class now; the old
        // procedural utilikit_entity_presave() frame no longer exists.
        if (($call['class'] ?? '') === self::class && $call['function'] === 'entityPresave') {
          return;
        }
      }
    }

    $serviceProvider = \Drupal::service('utilikit.service_provider');
    $serviceProvider->updateCssAndFile($classes);
  }

  /**
   * Determines whether an entity should be scanned for utility classes.
   *
   * Evaluates whether a given entity should be included in content scanning
   * operations. Excludes test entities and example content by default, and
   * allows other modules to alter the exclusion logic through a hook.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to evaluate for scanning inclusion.
   *
   * @return bool
   *   TRUE if the entity should be scanned, FALSE if it should be excluded.
   */
  public function shouldScanEntity(EntityInterface $entity): bool {
    if (str_starts_with($entity->getEntityTypeId(), 'utilikit_test')) {
      return FALSE;
    }

    if ($entity->getEntityTypeId() === 'node' && $entity->bundle() === 'utilikit_example') {
      return FALSE;
    }

    $exclude = FALSE;
    \Drupal::moduleHandler()->alter('utilikit_cleanup_exclude_entity', $exclude, $entity);

    return !$exclude;
  }

}
