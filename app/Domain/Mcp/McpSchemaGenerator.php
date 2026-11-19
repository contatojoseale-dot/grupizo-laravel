<?php

declare(strict_types=1);

namespace App\Domain\Mcp;

use ReflectionMethod;
use ReflectionNamedType;
use Reflector;
use stdClass;

/** PHP associative arrays used as MCP snapshots are JSON objects, not lists. */
final class McpSchemaGenerator implements \Mcp\Capability\Discovery\SchemaGeneratorInterface
{
    private \Mcp\Capability\Discovery\SchemaGenerator $delegate;
    public function __construct()
    {
        $this->delegate = new \Mcp\Capability\Discovery\SchemaGenerator(new \Mcp\Capability\Discovery\DocBlockParser());
    }
    public function generate(Reflector $reflection): array
    {
        $schema = $this->delegate->generate($reflection);
        if (!$reflection instanceof ReflectionMethod || !str_starts_with($reflection->getDeclaringClass()->getName(), 'Mcp')) {
            return $schema;
        }
        // The SDK represents parameterless methods with properties: {}.
        if (!is_array($schema['properties'] ?? null)) {
            return $schema;
        }
        if (isset($schema['properties']['scheduleType'])) {
            $schema['properties']['scheduleType']['enum'] = ['broadcast','poll','model_update'];
            $schema['properties']['scheduleType']['description'] = 'Copie schedule_type/type da consulta do agendamento: enquete usa poll; texto, imagem e áudio usam broadcast; modelo usa model_update.';
        }
        foreach ($reflection->getParameters() as $parameter) {
            $name = $parameter->getName();
            $type = $parameter->getType();
            if (!in_array($name, ['expectedState','snapshot','content','settings','model','preparedConfiguration','recovery'], true)
                || !isset($schema['properties'][$name]) || !$type instanceof ReflectionNamedType || $type->getName() !== 'array') {
                continue;
            }
            $property = $schema['properties'][$name];
            unset($property['items'],$property['minItems'],$property['maxItems']);
            $property['type'] = $parameter->allowsNull() ? ['object','null'] : 'object';
            if (($property['default'] ?? null) === []) {
                $property['default'] = new stdClass();
            }
            $schema['properties'][$name] = $property;
        }
        return $schema;
    }
    public function generateOutputSchema(Reflector $reflection): ?array
    {
        return $this->delegate->generateOutputSchema($reflection);
    }
}
