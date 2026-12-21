<?php

/**
 * @file
 * Post update functions for UtiliKit.
 */

declare(strict_types=1);

/**
 * Rebuilds the router and caches for the CSS update endpoint token handling.
 */
function utilikit_post_update_csrf_header_route(): void {
  // Intentionally empty. Running database updates flushes all caches, which
  // rebuilds the router so the CSS update route uses its new POST-only,
  // header-token requirements, and empties the page and render caches so
  // pages built before this change are regenerated with the new settings.
}

/**
 * Removes stored utility classes that fail validation.
 */
function utilikit_post_update_remove_invalid_known_classes(): void {
  // Versions up to 1.0.8 could store entries that are not valid UtiliKit
  // classes. The generator already ignores them, but they stay in state and
  // count toward the stored total. Running the stored set through the
  // content scanner's validator keeps only valid classes. A second run finds
  // nothing to remove, and a site with no stored classes is left unchanged.
  /** @var \Drupal\utilikit\Service\UtilikitStateManager $stateManager */
  $stateManager = \Drupal::service('utilikit.state_manager');
  $known = $stateManager->getKnownClasses();
  if ($known === []) {
    return;
  }

  // State is untyped storage, so drop non-strings before the validator,
  // which accepts strings only.
  $strings = array_filter($known, 'is_string');
  /** @var \Drupal\utilikit\Service\UtilikitContentScanner $scanner */
  $scanner = \Drupal::service('utilikit.content_scanner');
  $valid = array_values($scanner->validateUtilityClasses($strings));

  if (count($valid) !== count($known)) {
    $stateManager->setKnownClasses($valid);
  }
}
