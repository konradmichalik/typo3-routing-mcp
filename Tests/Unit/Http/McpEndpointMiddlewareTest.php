<?php

declare(strict_types=1);

/*
 * This file is part of the "typo3_routing_mcp" TYPO3 CMS extension.
 *
 * (c) 2026 Konrad Michalik <hej@konradmichalik.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KonradMichalik\Typo3RoutingMcp\Tests\Unit\Http;

use Composer\InstalledVersions;
use KonradMichalik\Ttt\Attribute\WithEnvVar;
use KonradMichalik\Ttt\Http\Requests;
use KonradMichalik\Typo3Routing\Authentication\{AccessGuard, BearerTokenAuthenticator};
use KonradMichalik\Typo3Routing\Http\{RouteUrlGenerator, SiteBasePathResolver};
use KonradMichalik\Typo3Routing\OpenApi\JsonSchemaMapper;
use KonradMichalik\Typo3Routing\Routing\{ControllerArgumentResolver, ControllerInvoker, EntityAccessGuard, RouteInvoker, RouteRegistry, SiteLanguageScope};
use KonradMichalik\Typo3RoutingMcp\Http\{McpAuthGuard, McpEndpointMiddleware};
use KonradMichalik\Typo3RoutingMcp\Mcp\{ExposurePolicy, InputSchemaFactory, OutputSchemaFactory, ToolCatalog, ToolInvoker};
use KonradMichalik\Typo3RoutingMcp\Tests\Unit\Fixtures\{CountDto, RecordingLogger, ToolInvokerProbeController};
use PHPUnit\Framework\Attributes\{CoversClass, DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\ServiceLocator;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\{Response, ServerRequest};
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Extbase\Persistence\Generic\Mapper\DataMapper;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;

use function count;

/**
 * McpEndpointMiddlewareTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
#[CoversClass(McpEndpointMiddleware::class)]
final class McpEndpointMiddlewareTest extends TestCase
{
    private const ENV_NAME = 'ROUTING_MCP_TEST_BEARER';
    private const TOKEN = 'test-token';

    #[Test]
    public function delegatesToTheNextHandlerForANonMcpPath(): void
    {
        $downstreamResponse = new Response('php://temp', 204);
        $middleware = $this->middleware();

        $result = $middleware->process(Requests::get('https://example.com/some/other/page')->build(), $this->handler($downstreamResponse));

        self::assertSame($downstreamResponse, $result);
    }

    #[Test]
    public function returnsABareNotFoundWhenNoBearerTokenIsConfigured(): void
    {
        $response = $this->middleware()->process(
            Requests::post('https://example.com/_mcp')->withHeader('Authorization', 'Bearer anything')->build(),
            $this->handler(new Response()),
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function returnsABareNotFoundForAWrongBearerToken(): void
    {
        $response = $this->middleware()->process(
            Requests::post('https://example.com/_mcp')->withHeader('Authorization', 'Bearer wrong')->build(),
            $this->handler(new Response()),
        );

        self::assertSame(404, $response->getStatusCode());
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function initializeReportsTheInstalledPackageVersionAsServerVersion(): void
    {
        $response = $this->initialize($this->middleware());

        /** @var array{result: array{serverInfo: array{name: string, version: string}}} $envelope */
        $envelope = json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame('TYPO3 Routing MCP', $envelope['result']['serverInfo']['name']);
        self::assertSame(InstalledVersions::getPrettyVersion('konradmichalik/typo3-routing-mcp'), $envelope['result']['serverInfo']['version']);
        self::assertNotSame('1.0.0', $envelope['result']['serverInfo']['version']);
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function initializeSucceedsAndReturnsASessionIdWithNoStoreCaching(): void
    {
        $response = $this->initialize($this->middleware());

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->hasHeader('Mcp-Session-Id'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('"protocolVersion"', (string) $response->getBody());
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function listsToolsInASecondIndependentRequestReusingTheSessionId(): void
    {
        $sessionId = $this->sessionIdFrom($this->initialize($this->middleware()));

        // A fresh middleware instance simulates a second, independent HTTP
        // request/PHP-FPM worker — proving FileSessionStore persistence, not
        // just in-object state shared within this test.
        $response = $this->middleware()->process(
            $this->mcpRequest(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $sessionId),
            $this->handler(new Response()),
        );

        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('"success"', $body);

        // The zero-argument "success" tool's inputSchema.properties must serialize as
        // a JSON object ("{}"), not an array ("[]") — Builder::addTool() does not
        // normalize this itself, unlike Tool::fromArray(), so McpEndpointMiddleware
        // must cast it to (object) before registration. json_decode(..., true) would
        // collapse both shapes to an identical PHP [] and hide a regression, so this
        // has to assert on the raw, un-decoded response string instead.
        self::assertStringContainsString('"properties":{}', $body);
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function listsToolsWithTheExactSerializedShape(): void
    {
        $sessionId = $this->sessionIdFrom($this->initialize($this->middleware()));
        $response = $this->middleware()->process(
            $this->mcpRequest(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $sessionId),
            $this->handler(new Response()),
        );

        self::assertSame(
            '{"jsonrpc":"2.0","id":2,"result":{"tools":[{"name":"success","inputSchema":{"type":"object","properties":{}},"description":"Returns a count.","annotations":{"readOnlyHint":true},"outputSchema":{"type":"object","properties":{"count":{"type":"integer"}},"required":["count"]}},{"name":"echo","inputSchema":{"type":"object","properties":{"id":{"type":"integer"}},"required":["id"]},"description":"Echoes the given id.","annotations":{"readOnlyHint":true}},{"name":"remove","inputSchema":{"type":"object","properties":{}},"description":"Deletes something.","annotations":{"readOnlyHint":false,"destructiveHint":true,"idempotentHint":true}},{"name":"html-page","inputSchema":{"type":"object","properties":{}},"description":"Answers with HTML.","annotations":{"readOnlyHint":true}}]}}',
            (string) $response->getBody(),
        );
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function listsToolAnnotationsWithMethodDerivedHints(): void
    {
        $tools = $this->listTools();

        self::assertSame(['readOnlyHint' => true], $tools['success']['annotations']);
        self::assertSame(['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true], $tools['remove']['annotations']);
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function listsAnOutputSchemaOnlyForAToolWhoseRouteDeclaresReturns(): void
    {
        $tools = $this->listTools();

        self::assertSame(
            ['type' => 'object', 'properties' => ['count' => ['type' => 'integer']], 'required' => ['count']],
            $tools['success']['outputSchema'],
        );
        self::assertArrayNotHasKey('outputSchema', $tools['echo']);
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function callsAToolAndReturnsStructuredContentNextToTheTextContent(): void
    {
        $sessionId = $this->sessionIdFrom($this->initialize($this->middleware()));

        $response = $this->middleware()->process(
            $this->mcpRequest([
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'tools/call',
                'params' => ['name' => 'success', 'arguments' => []],
            ], $sessionId),
            $this->handler(new Response()),
        );

        $envelope = json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['count' => 3], $envelope['result']['structuredContent']);
        self::assertJsonStringEqualsJsonString('{"count":3}', $envelope['result']['content'][0]['text']);
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function callsAToolReusingTheSessionIdAndReturnsTheRawArgumentsPassedThrough(): void
    {
        $sessionId = $this->sessionIdFrom($this->initialize($this->middleware()));

        $response = $this->middleware()->process(
            $this->mcpRequest([
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'tools/call',
                'params' => ['name' => 'echo', 'arguments' => ['id' => 42]],
            ], $sessionId),
            $this->handler(new Response()),
        );

        self::assertSame(200, $response->getStatusCode());
        $envelope = json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        $toolResultText = $envelope['result']['content'][0]['text'];
        $decoded = json_decode((string) $toolResultText, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(42, $decoded['id']);
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function toolsListStillSucceedsWithANonLocalhostHostHeader(): void
    {
        $sessionId = $this->sessionIdFrom($this->initialize($this->middleware()));

        $response = $this->middleware()->process(
            $this->mcpRequest(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $sessionId)
                ->withHeader('Host', 'staging.example.org'),
            $this->handler(new Response()),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function initializeResultCarriesUsageInstructionsForAgents(): void
    {
        $response = $this->initialize($this->middleware());

        self::assertStringContainsString('"instructions"', (string) $response->getBody());
        self::assertStringContainsString('RFC 9457', (string) $response->getBody());
    }

    #[Test]
    public function delegatesToTheNextHandlerForTheDefaultPathWhenACustomPathIsConfigured(): void
    {
        $downstreamResponse = new Response('php://temp', 204);

        $result = $this->middleware(endpointPath: '/agents/mcp')->process(
            Requests::get('https://example.com/_mcp')->build(),
            $this->handler($downstreamResponse),
        );

        self::assertSame($downstreamResponse, $result);
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function respondsOnTheConfiguredCustomPathInstead(): void
    {
        $response = $this->initialize($this->middleware(endpointPath: '/agents/mcp'), path: '/agents/mcp');

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->hasHeader('Mcp-Session-Id'));
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function fallsBackToTheDefaultPathWhenExtensionConfigurationThrowsForEndpointPath(): void
    {
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturnCallback(
            static fn (string $extension, string $path): string => match ($path) {
                'bearerTokenEnvName' => self::ENV_NAME,
                'endpointPath' => throw new RuntimeException('not configured', 1764700001),
                default => '',
            },
        );

        $response = $this->initialize($this->middleware(extensionConfiguration: $extensionConfiguration));

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->hasHeader('Mcp-Session-Id'));
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function listsToolsForAModernEraRequestWithoutAHandshake(): void
    {
        $response = $this->middleware()->process(
            $this->mcpRequest([
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/list',
                'params' => ['_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientCapabilities' => (object) [],
                ]],
            ])->withHeader('MCP-Protocol-Version', '2026-07-28')->withHeader('Mcp-Method', 'tools/list'),
            $this->handler(new Response()),
        );

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $envelope = json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertContains('success', array_column($envelope['result']['tools'], 'name'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function handshakeVersions(): array
    {
        return ['2025-06-18' => ['2025-06-18'], '2025-11-25' => ['2025-11-25']];
    }

    #[Test]
    #[DataProvider('handshakeVersions')]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function keepsServingHandshakeEraClientsThatSendTheVersionHeader(string $version): void
    {
        $initialize = $this->initialize($this->middleware(), version: $version);
        self::assertSame(200, $initialize->getStatusCode());
        self::assertStringContainsString('"protocolVersion":"'.$version.'"', (string) $initialize->getBody());

        $response = $this->middleware()->process(
            $this->mcpRequest(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $this->sessionIdFrom($initialize))
                ->withHeader('MCP-Protocol-Version', $version),
            $this->handler(new Response()),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"success"', (string) $response->getBody());
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function rejectsAnUnknownProtocolVersionHeaderWithBadRequest(): void
    {
        $sessionId = $this->sessionIdFrom($this->initialize($this->middleware()));

        $response = $this->middleware()->process(
            $this->mcpRequest(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $sessionId)
                ->withHeader('MCP-Protocol-Version', '1999-01-01'),
            $this->handler(new Response()),
        );

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function answersACorsPreflightWithTheBareNotFoundBecauseItCarriesNoAuthorization(): void
    {
        $response = $this->middleware()->process(
            (new ServerRequest('https://example.com/_mcp', 'OPTIONS'))
                ->withHeader('Origin', 'https://client.example.org')
                ->withHeader('Access-Control-Request-Method', 'POST'),
            $this->handler(new Response()),
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function answersARouteWithAHtmlBodyAsAnErrorResultNamingRouteAndContentType(): void
    {
        $sessionId = $this->sessionIdFrom($this->initialize($this->middleware()));

        $response = $this->middleware()->process(
            $this->mcpRequest([
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'tools/call',
                'params' => ['name' => 'html-page', 'arguments' => []],
            ], $sessionId),
            $this->handler(new Response()),
        );

        $envelope = json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertTrue($envelope['result']['isError']);
        self::assertStringContainsString('Route "page" returned a non-JSON response (Content-Type: text/html', $envelope['result']['content'][0]['text']);
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function logsOneToolCallEntryAndHandsTheLoggerToTheSdk(): void
    {
        $logger = new RecordingLogger();
        $sessionId = $this->sessionIdFrom($this->initialize($this->middleware(logger: $logger)));

        $this->middleware(logger: $logger)->process(
            $this->mcpRequest([
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'tools/call',
                'params' => ['name' => 'html-page', 'arguments' => []],
            ], $sessionId),
            $this->handler(new Response()),
        );

        $calls = array_values(array_filter($logger->records, static fn (array $record): bool => 'MCP tool called' === $record['message']));
        self::assertCount(1, $calls);
        self::assertSame(['tool' => 'html-page', 'route' => 'page', 'status' => 200], $calls[0]['context']);
        self::assertGreaterThan(1, count($logger->records), 'The SDK logs through the injected logger as well.');
    }

    #[Test]
    #[WithEnvVar(self::ENV_NAME, self::TOKEN)]
    public function handsTheLoggerToTheTransport(): void
    {
        $logger = new RecordingLogger();
        $oversized = str_repeat('a', 4 * 1024 * 1024 + 1);

        $response = $this->middleware(logger: $logger)->process(
            $this->mcpRequest(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => ['padding' => $oversized]]),
            $this->handler(new Response()),
        );

        self::assertSame(413, $response->getStatusCode());
        self::assertNotSame([], $logger->records);
    }

    private function initialize(McpEndpointMiddleware $middleware, string $path = '/_mcp', string $version = '2025-06-18'): ResponseInterface
    {
        return $middleware->process(
            $this->mcpRequest([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => $version,
                    'capabilities' => [],
                    'clientInfo' => ['name' => 'test-client', 'version' => '1.0.0'],
                ],
            ], path: $path),
            $this->handler(new Response()),
        );
    }

    /**
     * @return array<string, array<string, mixed>> tools/list entries keyed by tool name
     */
    private function listTools(): array
    {
        $sessionId = $this->sessionIdFrom($this->initialize($this->middleware()));
        $response = $this->middleware()->process(
            $this->mcpRequest(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $sessionId),
            $this->handler(new Response()),
        );

        /** @var array{result: array{tools: list<array{name: string}&array<string, mixed>>}} $envelope */
        $envelope = json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);

        $tools = [];
        foreach ($envelope['result']['tools'] as $tool) {
            $tools[$tool['name']] = $tool;
        }

        return $tools;
    }

    private function sessionIdFrom(ResponseInterface $response): string
    {
        return $response->getHeaderLine('Mcp-Session-Id');
    }

    /**
     * @param array<string, mixed> $jsonRpcBody
     */
    private function mcpRequest(array $jsonRpcBody, ?string $sessionId = null, string $path = '/_mcp'): ServerRequest
    {
        $site = $this->site();

        $builder = Requests::post('https://example.com'.$path)
            ->withHeader('Authorization', 'Bearer '.self::TOKEN)
            ->withJsonBody($jsonRpcBody)
            // A tools/call route runs the full RouteInvoker chain, which — like
            // ToolInvokerTest's own fixture — needs site/language attributes present
            // on the request (RouteUrlGenerator/SiteBasePathResolver read them).
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage());

        if (null !== $sessionId) {
            $builder->withHeader('Mcp-Session-Id', $sessionId);
        }

        return $builder->build();
    }

    private function site(): Site
    {
        return new Site('main', 1, [
            'base' => 'https://example.com/',
            'languages' => [
                ['languageId' => 0, 'title' => 'English', 'locale' => 'en_US.UTF-8', 'base' => 'https://example.com/'],
            ],
        ]);
    }

    private function handler(ResponseInterface $response): RequestHandlerInterface
    {
        return new class($response) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }

    private function middleware(string $endpointPath = '', ?ExtensionConfiguration $extensionConfiguration = null, ?LoggerInterface $logger = null): McpEndpointMiddleware
    {
        $extensionConfiguration ??= $this->defaultExtensionConfiguration($endpointPath);

        $registry = $this->registry();
        $exposurePolicy = new ExposurePolicy($registry, [
            'success' => ['name' => 'success', 'description' => 'Returns a count.', 'readOnly' => true, 'destructive' => null, 'idempotent' => null, 'excludedReason' => null],
            'echo' => ['name' => 'echo', 'description' => 'Echoes the given id.', 'readOnly' => true, 'destructive' => null, 'idempotent' => null, 'excludedReason' => null],
            'remove' => ['name' => 'remove', 'description' => 'Deletes something.', 'readOnly' => false, 'destructive' => null, 'idempotent' => null, 'excludedReason' => null],
            'page' => ['name' => 'html-page', 'description' => 'Answers with HTML.', 'readOnly' => true, 'destructive' => null, 'idempotent' => null, 'excludedReason' => null],
        ]);
        $schemas = new JsonSchemaMapper();
        $catalog = new ToolCatalog($registry, $exposurePolicy, new InputSchemaFactory($schemas), new OutputSchemaFactory($schemas));
        $logger ??= self::createStub(LoggerInterface::class);
        $invoker = new ToolInvoker(new RouteInvoker(
            $registry,
            new ControllerInvoker($registry, new ControllerArgumentResolver(
                $this->createMock(PersistenceManagerInterface::class),
                new EntityAccessGuard($this->createMock(DataMapper::class), $this->createMock(ConnectionPool::class), new Context()),
            ), $this->createMock(LogManager::class)),
            new AccessGuard($registry, new Context()),
            new RouteUrlGenerator($registry, new SiteBasePathResolver()),
            new SiteLanguageScope($this->createMock(SiteFinder::class), $this->createMock(LogManager::class)),
        ), $logger);
        $authGuard = new McpAuthGuard(new BearerTokenAuthenticator($extensionConfiguration), $extensionConfiguration);

        return new McpEndpointMiddleware($authGuard, $catalog, $invoker, $extensionConfiguration, $logger);
    }

    private function defaultExtensionConfiguration(string $endpointPath): ExtensionConfiguration
    {
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturnMap([
            ['typo3_routing_mcp', 'bearerTokenEnvName', self::ENV_NAME],
            ['typo3_routing_mcp', 'endpointPath', $endpointPath],
        ]);

        return $extensionConfiguration;
    }

    private function registry(): RouteRegistry
    {
        /** @var array<string, array{path: string, methods: list<string>, controller: string, env: string|null, requirements: array<string, string>}> $routes */
        $routes = [
            'success' => ['path' => '/api/success', 'methods' => ['GET'], 'controller' => 'probe::success', 'env' => null, 'requirements' => []],
            'echo' => ['path' => '/api/echo/{id}', 'methods' => ['GET'], 'controller' => 'probe::echoId', 'env' => null, 'requirements' => ['id' => '\d+']],
            'remove' => ['path' => '/api/remove', 'methods' => ['DELETE'], 'controller' => 'probe::emptyBody', 'env' => null, 'requirements' => []],
            'page' => ['path' => '/api/page', 'methods' => ['GET'], 'controller' => 'probe::nonJson', 'env' => null, 'requirements' => []],
        ];

        /** @var array<string, list<array{name: string, type: string|null, source: string, nullable: bool, hasDefault: bool, default: mixed}>> $arguments */
        $arguments = [
            'success' => [],
            'echo' => [['name' => 'id', 'type' => 'int', 'source' => 'path', 'nullable' => false, 'hasDefault' => false, 'default' => null]],
            'remove' => [],
            'page' => [],
        ];

        $locator = new ServiceLocator([
            'probe' => static fn (): ToolInvokerProbeController => new ToolInvokerProbeController(),
        ]);

        $returns = [
            'success' => [['status' => 200, 'schema' => CountDto::class, 'collection' => false, 'description' => null]],
        ];

        return new RouteRegistry($routes, $locator, arguments: $arguments, returns: $returns);
    }
}
