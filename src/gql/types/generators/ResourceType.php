<?php

namespace anvildev\booked\gql\types\generators;

use anvildev\booked\elements\BookableResource;
use anvildev\booked\gql\interfaces\elements\ResourceInterface;
use anvildev\booked\gql\types\elements\BookableResource as ResourceObjectType;
use Craft;
use craft\gql\base\GeneratorInterface;
use craft\gql\base\ObjectType;
use craft\gql\base\SingleGeneratorInterface;
use craft\gql\GqlEntityRegistry;

class ResourceType implements GeneratorInterface, SingleGeneratorInterface
{
    public static function generateTypes(mixed $context = null): array
    {
        $type = static::generateType(null);
        return [$type->name => $type];
    }

    public static function generateType(mixed $context): ObjectType
    {
        $typeName = BookableResource::gqlTypeNameByContext(null);

        return GqlEntityRegistry::getOrCreate($typeName, fn() => new ResourceObjectType([
            'name' => $typeName,
            'fields' => fn() => Craft::$app->getGql()->prepareFieldDefinitions(
                ResourceInterface::getFieldDefinitions(),
                $typeName,
            ),
        ]));
    }
}
