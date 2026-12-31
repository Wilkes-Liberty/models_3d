<?php

declare(strict_types=1);

namespace Drupal\Tests\models_3d_generation\Kernel;

use Drupal\Core\Flood\MemoryBackend;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\models_3d_generation\Controller\GenerationController;
use Drupal\models_3d_generation\Form\GenerationSettings;
use Drupal\models_3d_generation\GenerationBridge;
use Drupal\models_3d_generation\Provider;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Exercises generation with Drupal routing and local provider responses.
 *
 * @group models_3d
 */
#[\PHPUnit\Framework\Attributes\Group('models_3d')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class GenerationTest extends KernelTestBase {

  private const BASE = 'https://models.example.org/api/';
  private const SOLID = "solid test\nfacet normal 0 0 1\nouter loop\nvertex 0 0 0\nvertex 1 0 0\nvertex 0 1 0\nendloop\nendfacet\nendsolid test\n";

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'file', 'filter', 'media', 'image',
    'models_3d', 'models_3d_generation',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'user', 'models_3d_generation']);
  }

  /**
   * Selects a synthetic provider. All outbound requests use a mock handler.
   */
  private function provider(string $protocol = 'proxy', string $base = self::BASE): void {
    $this->setSetting('models_3d_generation', [
      'endpoint' => $base,
      'allowed_endpoints' => [$base],
      'protocol' => $protocol,
      'resources' => $protocol === 'direct' ? ['create' => 'build', 'status' => 'progress', 'model' => 'surface'] : NULL,
    ]);
  }

  /**
   * Requires site approval, an exact allowlist match and a role grant.
   */
  public function testRouteAccess(): void {
    $this->container->get('router.builder')->rebuild();
    $builder = $this->container->get('form_builder');
    $this->assertTrue($builder->getForm(GenerationSettings::class)['enabled']['#disabled']);
    $this->provider();
    $this->assertFalse($builder->getForm(GenerationSettings::class)['enabled']['#disabled']);
    $this->assertSame([], GenerationBridge::routes());
    $this->config('models_3d_generation.settings')->set('enabled', TRUE)->save();
    $this->assertSame([], GenerationBridge::routes());
    $account = $this->createMock(AccountInterface::class);
    $account->method('hasPermission')->willReturnCallback(static fn ($name) => $name === 'use 3d model generation');
    $this->container->get('current_user')->setAccount($account);
    $this->assertSame([
      'token' => '/session/token',
      'create' => '/models-3d/generate/create',
      'status' => '/models-3d/generate/status',
      'model' => '/models-3d/generate/model',
    ], GenerationBridge::routes());
    $this->config('models_3d_generation.settings')->set('enabled', FALSE)->save();
    $this->assertSame([], GenerationBridge::routes());
    $this->config('models_3d_generation.settings')->set('enabled', TRUE)->save();
    $this->setSetting('models_3d_generation', [
      'endpoint' => self::BASE,
      'allowed_endpoints' => ['https://other.example.org/'],
      'protocol' => 'proxy',
    ]);
    $this->assertSame([], GenerationBridge::routes());
    $this->provider('unknown');
    $this->assertNull(Provider::configured());
    foreach ([
      'http://models.example.org/',
      'https://127.0.0.1/',
      'https://models.example.org:444/',
      'https://user@models.example.org/',
      self::BASE . '../',
      self::BASE . '?other=1',
      self::BASE . '#fragment',
    ] as $base) {
      $this->provider('proxy', $base);
      $this->assertNull(Provider::configured());
    }
  }

  /**
   * Direct services must declare a complete set of local resource names.
   */
  public function testDirectResources(): void {
    $settings = [
      'endpoint' => self::BASE,
      'protocol' => 'direct',
      'allowed_endpoints' => [self::BASE],
    ];
    $invalid = [
      NULL,
      [],
      ['create' => 'start'],
      ['create' => '../other', 'model' => 'get', 'status' => 'poll'],
      ['create' => 'https://other.example.org', 'model' => 'get', 'status' => 'poll'],
      ['create' => 'post', 'status' => 'poll', 'model' => 'post'],
    ];
    foreach ($invalid as $resources) {
      $this->setSetting('models_3d_generation', $settings + ['resources' => $resources]);
      $this->assertNull(Provider::configured());
    }
  }

  /**
   * Constructs an offline controller with a private flood store.
   */
  private function controller(MockHandler $mock): GenerationController {
    return new GenerationController(
      new Client(['handler' => HandlerStack::create($mock)]),
      new MemoryBackend(new RequestStack()),
      new NullLogger(),
      $this->container->get('config.factory'),
    );
  }

  /**
   * Builds a form submission from the current site.
   */
  private function submission(): Request {
    $request = Request::create('/models-3d/generate/create', 'POST', ['h' => '1.8', 'w' => '70']);
    $request->headers->set('X-CSRF-Token', 'test');
    $request->headers->set('Origin', $request->getSchemeAndHttpHost());
    $request->setSession(new Session(new MockArraySessionStorage()));
    return $request;
  }

  /**
   * Checks a rejection independently of the error document.
   */
  private function denied(GenerationController $controller, Request $request, string $action, int $code = 403): void {
    try {
      $controller->request($action, $request);
      $this->fail('Unexpected success for ' . $action);
    }
    catch (HttpException $error) {
      $this->assertSame($code, $error->getStatusCode());
    }
  }

  /**
   * Validates browser sessions, both protocols and complete streamed output.
   */
  public function testJobs(): void {
    $this->config('models_3d_generation.settings')->set('enabled', TRUE)->save();
    $remote = str_repeat('a', 64);
    foreach (['proxy', 'direct'] as $protocol) {
      $this->provider($protocol);
      $mock = new MockHandler([
        new Response(200, [], json_encode(['sessionID' => $remote, 'other' => 'private'])),
        new Response(200, [], '{"status":"Done","other":"private"}'),
        new Response(200, [], self::SOLID . self::SOLID),
      ]);
      $controller = $this->controller($mock);
      $create = $this->submission();
      $reply = $controller->request('create', $create);
      $this->assertTrue($reply->headers->hasCacheControlDirective('no-store'));
      $this->assertStringNotContainsString($remote, $reply->getContent());
      $id = json_decode($reply->getContent(), TRUE)['sessionID'];
      $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $id);
      $direct = $protocol === 'direct';
      $this->assertSame(self::BASE . ($direct ? 'build' : 'create') . '?h=1.8&w=70', (string) $mock->getLastRequest()->getUri());
      $read = Request::create('/models-3d/generate/status', 'GET', ['id' => $id]);
      $read->setSession(new Session(new MockArraySessionStorage()));
      $this->denied($controller, $read, 'status');
      $read->setSession($create->getSession());
      $this->provider($direct ? 'proxy' : 'direct');
      $this->denied($controller, $read, 'model');
      $this->provider($protocol, 'https://other.example.org/');
      $this->denied($controller, $read, 'status');
      $this->provider($protocol);
      $this->assertSame('{"status":"Done"}', $controller->request('status', $read)->getContent());
      $this->assertSame(self::BASE . ($direct ? 'progress?id=' : 'status?session=') . $remote, (string) $mock->getLastRequest()->getUri());
      $response = $controller->request('model', $read);
      $this->assertSame(self::BASE . ($direct ? 'surface' : 'fetch') . '?id=' . $remote, (string) $mock->getLastRequest()->getUri());
      $this->assertSame('model/stl', $response->headers->get('Content-Type'));
      $this->assertSame((string) (2 * strlen(self::SOLID)), $response->headers->get('Content-Length'));
      ob_start();
      $response->sendContent();
      $this->assertSame(self::SOLID . self::SOLID, ob_get_clean());
      $session = $create->getSession();
      $jobs = $session->get('models_3d_generation.jobs');
      $jobs[$id]['expires'] = time() - 1;
      $session->set('models_3d_generation.jobs', $jobs);
      $this->denied($controller, $read, 'model');
    }
  }

  /**
   * Invalid requests cannot contact the provider or consume a job.
   */
  public function testRejectedRequests(): void {
    $mock = new MockHandler();
    $controller = $this->controller($mock);
    $this->provider();
    $this->denied($controller, $this->submission(), 'create');
    $this->config('models_3d_generation.settings')->set('enabled', TRUE)->save();
    $this->denied($controller, $this->submission(), 'unknown');
    $this->denied($controller, $this->submission(), 'model', 405);
    $this->denied($controller, Request::create('/'), 'create', 405);
    foreach ([
      ['Origin', 'null'],
      ['Origin', 'https://other.example.org'],
      ['Sec-Fetch-Site', 'same-site'],
      ['Sec-Fetch-Site', 'cross-site'],
      ['X-CSRF-Token', ' '],
    ] as [$name, $value]) {
      $request = $this->submission();
      $request->headers->set($name, $value);
      $this->denied($controller, $request, 'create');
    }
    foreach (['NaN', 'INF', '-1', '0.4', '3.1', ['1.8']] as $height) {
      $request = $this->submission();
      $request->request->replace(['h' => $height, 'w' => '70']);
      $this->denied($controller, $request, 'create', 400);
    }
    $request = $this->submission();
    $request->request->set('url', self::BASE);
    $this->denied($controller, $request, 'create', 400);
    $this->assertNull($mock->getLastRequest());
  }

  /**
   * Evicts old jobs and limits work without reaching the service again.
   */
  public function testQuotas(): void {
    $this->config('models_3d_generation.settings')->set('enabled', TRUE)->save();
    $this->provider();
    $mock = new MockHandler();
    $controller = $this->controller($mock);
    $create = $this->submission();
    $ids = [];
    for ($index = 0; $index < 12; $index++) {
      $mock->append(new Response(200, [], json_encode(['sessionID' => bin2hex(random_bytes(32))])));
      $ids[] = json_decode($controller->request('create', $create)->getContent(), TRUE)['sessionID'];
    }
    $this->assertSame(array_slice($ids, -4), array_keys($create->getSession()->get('models_3d_generation.jobs')));
    $expired = Request::create('/', 'GET', ['id' => $ids[0]]);
    $expired->setSession($create->getSession());
    $this->denied($controller, $expired, 'model');
    $this->denied($controller, $create, 'create', 429);
    $this->assertCount(0, $mock);
  }

  /**
   * Rejects redirects, malformed data and partial transfers without fallback.
   */
  public function testInvalidResponses(): void {
    $this->config('models_3d_generation.settings')->set('enabled', TRUE)->save();
    $this->provider();
    $mock = new MockHandler([
      new Response(302, ['Location' => self::BASE . 'unexpected']),
      new Response(200, [], str_repeat(' ', 65537)),
      new Response(200, [], '{"sessionID":"invalid"}'),
      new Response(200, [], json_encode(['sessionID' => str_repeat('a', 64)])),
      new Response(200, [], '{"status":" "}'),
      new Response(200, [], ''),
      new Response(200, [], "solid x\nfacet normal 0 0 1\nendsolid x\n"),
      new Response(200, ['Content-Length' => (string) (strlen(self::SOLID) + 1)], self::SOLID),
      new Response(200, ['Content-Encoding' => 'gzip'], self::SOLID),
    ]);
    $controller = $this->controller($mock);
    $create = $this->submission();
    for ($index = 0; $index < 3; $index++) {
      $this->assertSame(502, $controller->request('create', $create)->getStatusCode());
    }
    $id = json_decode($controller->request('create', $create)->getContent(), TRUE)['sessionID'];
    $read = Request::create('/', 'GET', ['id' => $id]);
    $read->setSession($create->getSession());
    foreach (['status', 'model', 'model', 'model', 'model'] as $action) {
      $response = $controller->request($action, $read);
      $this->assertSame(502, $response->getStatusCode());
      $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }
    $this->assertCount(0, $mock);
  }

}
