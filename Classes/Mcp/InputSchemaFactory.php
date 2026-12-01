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

namespace KonradMichalik\Typo3RoutingMcp\Mcp;

use KonradMichalik\Typo3Routing\OpenApi\JsonSchemaMapper;
use KonradMichalik\Typo3Routing\Routing\ArgumentConstraints;

use function array_intersect_key;
use function in_array;

/**
 * InputSchemaFactory.
 *
 * Wraps the core's JsonSchemaMapper per argument into one flat JSON Schema object — MCP's tool
 * inputSchema has no path/query/body distinction the way OpenAPI does; tools/call's "arguments" is
 * itself a flat key→value bag. See docs/superpowers/specs/
 * 2026-07-29-toolcatalog-inputschemafactory-design.md §2.
 *
 * @internal
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
final readonly class InputSchemaFactory
{
    public function __construct(
        private JsonSchemaMapper $schemas,
    ) {}

    /**
     * @param list<array{name: string, type: string|null, source: string, nullable: bool, hasDefault: bool, default: mixed, min?: int|float, max?: int|float, minLength?: int, maxLength?: int}> $arguments
     * @param array<string, string>                                                                                                                                                              $requirements
     * @param array<string, string>                                                                                                                                                              $descriptions
     * @param bool                                                                                                                                                                               $utf8         whether the route matches in UTF-8 mode, see RouteRegistry::routeNeedsUtf8()
     *
     * @return array{type: 'object', properties: array<string, mixed>, required?: list<string>}
     */
    public function build(array $arguments, array $requirements, array $descriptions = [], bool $utf8 = false): array
    {
        $properties = [];
        $required = [];

        foreach ($arguments as $argument) {
            if (in_array($argument['source'], ['request', 'host', 'upload'], true)) {
                continue;
            }

            $properties[$argument['name']] = $this->propertyFor($argument, $requirements, $descriptions[$argument['name']] ?? null, $utf8);

            if (!$argument['hasDefault'] && !$argument['nullable']) {
                $required[] = $argument['name'];
            }
        }

        $result = ['type' => 'object', 'properties' => $properties];
        if ([] !== $required) {
            $result['required'] = $required;
        }

        return $result;
    }

    /**
     * @param array{name: string, type: string|null, source: string, nullable: bool, hasDefault: bool, default: mixed, min?: int|float, max?: int|float, minLength?: int, maxLength?: int} $argument
     * @param array<string, string>                                                                                                                                                        $requirements
     *
     * @return array<string, mixed>
     */
    private function propertyFor(array $argument, array $requirements, ?string $description, bool $utf8): array
    {
        $pattern = $requirements[$argument['name']] ?? null;
        $schema = $this->schemas->schemaForType($argument['type'], '' === $pattern ? null : $pattern, array_intersect_key($argument, ArgumentConstraints::KEYS), $utf8);

        $property = 'variadic' === $argument['source']
            ? ['type' => 'array', 'items' => $schema]
            : $schema;

        return null === $description ? $property : [...$property, 'description' => $description];
    }
}
