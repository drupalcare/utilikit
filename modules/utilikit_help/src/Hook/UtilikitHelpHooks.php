<?php

namespace Drupal\utilikit_help\Hook;

use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\utilikit\Hook\UtilikitHooks;

/**
 * Hook implementations for utilikit_help.
 */
class UtilikitHelpHooks {

  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
  ) {}

  /**
   * Implements hook_help().
   *
   * Provides contextual help throughout the Drupal admin interface.
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name === 'help.page.utilikit_help') {
      return UtilikitHooks::renderReadme();
    }
    return NULL;
  }

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme($existing, $type, $theme, $path): array {
    return [
      'utilikit_help_page' => [
        'variables' => [],
        'template' => 'utilikit-help-page',
      ],
    ];
  }

  /**
   * Implements hook_page_attachments().
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$attachments): void {
    if ($this->routeMatch->getRouteName() !== 'utilikit_help.documentation') {
      return;
    }
    UtilikitHooks::attachInlineSettings($attachments, 'utilikit_help/help');
  }

}
