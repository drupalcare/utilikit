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
