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

namespace KonradMichalik\Typo3RoutingMcp\Tests\Functional\Http;

use Mcp\Schema\Enum\ProtocolVersion;
use PHPUnit\Framework\Attributes\{CoversNothing, Test};
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

use function array_column;
use function end;

/**
 * McpEndpointTest.
 *
 * Drives /_mcp through the real frontend middleware stack with the sitepackage
 * fixture, so middleware registration, DI wiring, route discovery and the SDK
 * transport are exercised together. SDK bumps change the protocol behaviour
 * without touching this extension, which the unit tests cannot see.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
#[CoversNothing]
final class McpEndpointTest extends FunctionalTestCase
{
    private const TOKEN = 'functional-test-token';
    private const ENV_NAME = 'ROUTING_MCP_BEARER_TOKEN';

    protected array $coreExtensionsToLoad = ['extbase'];

    protected array $testExtensionsToLoad = [
        'konradmichalik/typo3-routing',
        'konradmichalik/typo3-routing-mcp',
        '../Tests/Acceptance/Fixtures/packages/sitepackage',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->get(SiteWriter::class)->createNewBasicSite('test', 1, 'https://localhost/');
        $_ENV[self::ENV_NAME] = self::TOKEN;
    }

    protected function tearDown(): void
    {
        unset($_ENV[self::ENV_NAME]);

        parent::tearDown();
    }

    #[Test]
    public function servesTheNewestHandshakeRevisionThroughInitializeToolsListAndToolsCall(): void
    {
        $version = ProtocolVersion::latestHandshake()->value;

        $initialize = $this->post([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => $version,
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'functional-test', 'version' => '1.0.0'],
            ],
        ]);
        self::assertSame(200, $initialize->getStatusCode(), (string) $initialize->getBody());
        self::assertSame($version, $this->decode($initialize)['result']['protocolVersion']);
        $sessionId = $initialize->getHeaderLine('Mcp-Session-Id');
        self::assertNotSame('', $sessionId);

        $session = ['Mcp-Session-Id' => $sessionId, 'MCP-Protocol-Version' => $version];
        $notified = $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $session);
        self::assertSame(202, $notified->getStatusCode());

        $list = $this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $session);
        self::assertSame(200, $list->getStatusCode(), (string) $list->getBody());
        self::assertContains('greet', array_column($this->decode($list)['result']['tools'], 'name'));

        $call = $this->post([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'greet', 'arguments' => ['name' => 'Functional']],
        ], $session);
        self::assertSame(200, $call->getStatusCode(), (string) $call->getBody());
        $result = $this->decode($call)['result'];
        self::assertFalse($result['isError'] ?? false);
        self::assertSame(['message' => 'Hello, Functional!'], $result['structuredContent']);
    }

    #[Test]
    public function servesAStatelessToolsListForTheNewestModernRevision(): void
    {
        $modernVersions = ProtocolVersion::modernVersions();
        $version = end($modernVersions)->value;

        $response = $this->post([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/list',
            'params' => ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => $version,
                'io.modelcontextprotocol/clientCapabilities' => (object) [],
            ]],
        ], ['MCP-Protocol-Version' => $version, 'Mcp-Method' => 'tools/list']);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertFalse($response->hasHeader('Mcp-Session-Id'));
        self::assertContains('greet', array_column($this->decode($response)['result']['tools'], 'name'));
    }

    #[Test]
    public function answersNotFoundWithoutABearerToken(): void
    {
        $response = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], token: null);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    #[Test]
    public function answersNotFoundWhenTheTokenEnvironmentVariableIsUnset(): void
    {
        unset($_ENV[self::ENV_NAME]);
        $response = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }

    /**
     * @param array<string, mixed>  $message
     * @param array<string, string> $headers
     */
    private function post(array $message, array $headers = [], ?string $token = self::TOKEN): ResponseInterface
    {
        $request = (new InternalRequest('https://localhost/_mcp'))
            ->withMethod('POST')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json, text/event-stream');
        if (null !== $token) {
            $request = $request->withHeader('Authorization', 'Bearer '.$token);
        }
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $request->getBody()->write(json_encode($message, \JSON_THROW_ON_ERROR));

        return $this->executeFrontendSubRequest($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
