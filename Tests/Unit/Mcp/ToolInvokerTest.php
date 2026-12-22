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

namespace KonradMichalik\Typo3RoutingMcp\Tests\Unit\Mcp;

use KonradMichalik\Ttt\Http\RequestBuilder;
use KonradMichalik\Typo3Routing\Authentication\AccessGuard;
use KonradMichalik\Typo3Routing\Http\{RouteUrlGenerator, SiteBasePathResolver};
use KonradMichalik\Typo3Routing\Routing\{ControllerArgumentResolver, ControllerInvoker, EntityAccessGuard, RouteInvoker, RouteRegistry, SiteLanguageScope};
use KonradMichalik\Typo3RoutingMcp\Mcp\ToolInvoker;
use KonradMichalik\Typo3RoutingMcp\Tests\Unit\Fixtures\ToolInvokerProbeController;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\Content\TextContent;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Extbase\Persistence\Generic\Mapper\DataMapper;
use TYPO3\CMS\Extbase\Persistence\PersistenceManagerInterface;

/**
 * ToolInvokerTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
final class ToolInvokerTest extends TestCase
{
    #[Test]
    public function returnsASuccessResultForAJsonResponse(): void
    {
        $result = $this->toolInvoker()->invoke('success', 'success', [], $this->request());

        self::assertFalse($result->isError);
        self::assertCount(1, $result->content);
        $content = $result->content[0];
        self::assertInstanceOf(TextContent::class, $content);
        self::assertJsonStringEqualsJsonString('{"count":3}', (string) $content->text);
        self::assertSame(['count' => 3], $result->structuredContent);
    }

    #[Test]
    public function carriesNoStructuredContentForAJsonListBody(): void
    {
        $result = $this->toolInvoker()->invoke('listBody', 'listBody', [], $this->request());

        self::assertFalse($result->isError);
        self::assertNull($result->structuredContent);
    }

    #[Test]
    public function keepsAnEmptyJsonObjectAnObject(): void
    {
        $result = $this->toolInvoker()->invoke('emptyObject', 'emptyObject', [], $this->request());

        self::assertSame('{"structuredContent":{}}', json_encode(['structuredContent' => $result->structuredContent], \JSON_THROW_ON_ERROR));
        $content = $result->content[0];
        self::assertInstanceOf(TextContent::class, $content);
        self::assertSame('{}', $content->text);
    }

    #[Test]
    public function returnsTheFullProblemDocumentAsAnErrorResultForAnHttpProblemException(): void
    {
        $result = $this->toolInvoker()->invoke('problem', 'problem', [], $this->request());

        self::assertTrue($result->isError);
        self::assertNull($result->structuredContent);
        $content = $result->content[0];
        self::assertInstanceOf(TextContent::class, $content);
        $decoded = json_decode((string) $content->text, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('about:blank', $decoded['type']);
        self::assertSame('Not Found', $decoded['title']);
        self::assertSame(404, $decoded['status']);
        self::assertSame('Course not found', $decoded['detail']);
    }

    #[Test]
    public function throwsForANonJsonResponse(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessageMatches('/"nonJson".*Content-Type: text\/html/');
        $this->expectExceptionCode(1800099552);

        $this->toolInvoker()->invoke('nonJson', 'nonJson', [], $this->request());
    }

    #[Test]
    public function throwsForAResponseLabelledJsonButNotValidJson(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessageMatches('/malformedJson/i');
        $this->expectExceptionCode(1764700201);

        $this->toolInvoker()->invoke('malformedJson', 'malformedJson', [], $this->request());
    }

    #[Test]
    public function returnsANullContentSuccessResultForAnEmptyJsonBody(): void
    {
        $result = $this->toolInvoker()->invoke('emptyBody', 'emptyBody', [], $this->request());

        self::assertFalse($result->isError);
        $content = $result->content[0];
        self::assertInstanceOf(TextContent::class, $content);
        self::assertSame('null', $content->text);
        self::assertNull($result->structuredContent);
    }

    #[Test]
    public function returnsTextContentWithoutStructuredContentForAnObjectKeyStartingWithANulByte(): void
    {
        $result = $this->toolInvoker()->invoke('nulByteKey', 'nulByteKey', [], $this->request());

        self::assertFalse($result->isError);
        $content = $result->content[0];
        self::assertInstanceOf(TextContent::class, $content);
        self::assertSame("{\n    \"\\u0000id\": 7\n}", $content->text);
        self::assertNull($result->structuredContent);
    }

    #[Test]
    public function keepsNonAsciiCharactersUnescapedInTheTextContent(): void
    {
        $result = $this->toolInvoker()->invoke('umlauts', 'umlauts', [], $this->request());

        $content = $result->content[0];
        self::assertInstanceOf(TextContent::class, $content);
        self::assertStringContainsString('"street": "Straße"', (string) $content->text);
        self::assertStringContainsString('"owner": "Müller"', (string) $content->text);
        self::assertStringContainsString('"price": "5 €"', (string) $content->text);
        self::assertStringNotContainsString('\\u', (string) $content->text);
    }

    #[Test]
    public function passesArgumentsThroughToTheRoute(): void
    {
        $result = $this->toolInvoker()->invoke('echo', 'echo', ['id' => 42], $this->request());

        self::assertFalse($result->isError);
        $content = $result->content[0];
        self::assertInstanceOf(TextContent::class, $content);
        self::assertJsonStringEqualsJsonString('{"id":42}', $content->text);
    }

    #[Test]
    public function logsOneInfoLineWithToolRouteAndStatusAndNeverTheArguments(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'MCP tool called',
            ['tool' => 'tool-echo', 'route' => 'echo', 'status' => 200],
        );

        $this->toolInvoker($logger)->invoke('tool-echo', 'echo', ['id' => 42], $this->request());
    }

    #[Test]
    public function stillLogsTheCallWhenTheRouteAnswersWithANonJsonBody(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(
            'MCP tool called',
            ['tool' => 'tool-nonJson', 'route' => 'nonJson', 'status' => 200],
        );

        try {
            $this->toolInvoker($logger)->invoke('tool-nonJson', 'nonJson', [], $this->request());
            self::fail('Expected a ToolCallException.');
        } catch (ToolCallException) {
        }
    }

    private function toolInvoker(?LoggerInterface $logger = null): ToolInvoker
    {
        return new ToolInvoker($this->routeInvoker(), $logger ?? self::createStub(LoggerInterface::class));
    }

    private function routeInvoker(): RouteInvoker
    {
        $registry = $this->registry();

        return new RouteInvoker(
            $registry,
            new ControllerInvoker($registry, new ControllerArgumentResolver(
                $this->createMock(PersistenceManagerInterface::class),
                new EntityAccessGuard($this->createMock(DataMapper::class), $this->createMock(ConnectionPool::class), new Context()),
            ), $this->createMock(LogManager::class)),
            new AccessGuard($registry, new Context()),
            new RouteUrlGenerator($registry, new SiteBasePathResolver()),
            new SiteLanguageScope($this->createMock(SiteFinder::class), $this->createMock(LogManager::class)),
        );
    }

    private function registry(): RouteRegistry
    {
        /** @var array<string, array{path: string, methods: list<string>, controller: string, env: string|null, requirements: array<string, string>}> $routes */
        $routes = [
            'success' => ['path' => '/api/success', 'methods' => ['GET'], 'controller' => 'probe::success', 'env' => null, 'requirements' => []],
            'problem' => ['path' => '/api/problem', 'methods' => ['GET'], 'controller' => 'probe::problem', 'env' => null, 'requirements' => []],
            'nonJson' => ['path' => '/api/non-json', 'methods' => ['GET'], 'controller' => 'probe::nonJson', 'env' => null, 'requirements' => []],
            'malformedJson' => ['path' => '/api/malformed', 'methods' => ['GET'], 'controller' => 'probe::malformedJson', 'env' => null, 'requirements' => []],
            'emptyBody' => ['path' => '/api/empty', 'methods' => ['GET'], 'controller' => 'probe::emptyBody', 'env' => null, 'requirements' => []],
            'echo' => ['path' => '/api/echo/{id}', 'methods' => ['GET'], 'controller' => 'probe::echoId', 'env' => null, 'requirements' => ['id' => '\d+']],
            'listBody' => ['path' => '/api/list', 'methods' => ['GET'], 'controller' => 'probe::listBody', 'env' => null, 'requirements' => []],
            'emptyObject' => ['path' => '/api/empty-object', 'methods' => ['GET'], 'controller' => 'probe::emptyObject', 'env' => null, 'requirements' => []],
            'nulByteKey' => ['path' => '/api/nul-byte-key', 'methods' => ['GET'], 'controller' => 'probe::nulByteKey', 'env' => null, 'requirements' => []],
            'umlauts' => ['path' => '/api/umlauts', 'methods' => ['GET'], 'controller' => 'probe::umlauts', 'env' => null, 'requirements' => []],
        ];

        /** @var array<string, list<array{name: string, type: string|null, source: string, nullable: bool, hasDefault: bool, default: mixed}>> $arguments */
        $arguments = [
            'success' => [],
            'problem' => [],
            'nonJson' => [],
            'malformedJson' => [],
            'emptyBody' => [],
            'echo' => [['name' => 'id', 'type' => 'int', 'source' => 'path', 'nullable' => false, 'hasDefault' => false, 'default' => null]],
            'listBody' => [],
            'emptyObject' => [],
            'nulByteKey' => [],
            'umlauts' => [],
        ];

        $locator = new ServiceLocator([
            'probe' => static fn (): ToolInvokerProbeController => new ToolInvokerProbeController(),
        ]);

        return new RouteRegistry($routes, $locator, arguments: $arguments);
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

    private function request(): ServerRequest
    {
        $site = $this->site();

        return (new RequestBuilder('GET', 'https://example.com/mcp'))
            ->withAttribute('site', $site)
            ->withAttribute('language', $site->getDefaultLanguage())
            ->build();
    }
}
