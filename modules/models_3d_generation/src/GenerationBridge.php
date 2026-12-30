<?php

declare(strict_types=1);

namespace Drupal\models_3d_generation;

use Drupal\Core\Url;
use Drupal\models_3d_generation\Controller\GenerationController;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Supplies local generation routes to compatible viewers.
 */
final class GenerationBridge {

  /**
   * Returns the local route map or an empty array for a view-only scene.
   */
  public static function routes(): array {
    if (!\Drupal::moduleHandler()->moduleExists('models_3d_generation')
      || !Provider::configured()
      || \Drupal::config('models_3d_generation.settings')->get('enabled') !== TRUE) {
      return [];
    }
    $name = 'models_3d_generation.generate';
    try {
      $route = \Drupal::service('router.route_provider')->getRouteByName($name);
      $controller = '\\' . GenerationController::class;
      if ($route->getPath() !== '/models-3d/generate/{action}'
        || $route->getDefault('_controller') !== $controller . '::request'
        || $route->getRequirement('_custom_access') !== $controller . '::access'
        || $route->getRequirement('_permission') !== 'use 3d model generation'
        || $route->getRequirement('_csrf_request_header_token') !== 'TRUE'
        || !$route->getOption('no_cache')) {
        return [];
      }
      $routes = ['token' => Url::fromRoute('system.csrftoken')->toString()];
      foreach (['create', 'status', 'model'] as $action) {
        $url = Url::fromRoute($name, ['action' => $action]);
        if (!$url->access()) {
          return [];
        }
        $routes[$action] = $url->toString();
      }
      foreach ($routes as $action => $path) {
        $suffix = $action === 'token' ? 'session/token' : 'models-3d/generate/' . $action;
        if (!preg_match('~^/(?:[a-zA-Z0-9_-]+/)*' . $suffix . '$~D', $path)) {
          return [];
        }
      }
      return $routes;
    }
    catch (RouteNotFoundException) {
      return [];
    }
  }

}
