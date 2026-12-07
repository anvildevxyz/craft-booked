<?php

namespace anvildev\booked\gql\interfaces\elements;

use anvildev\booked\gql\types\generators\ResourceType;
use Craft;
use craft\gql\GqlEntityRegistry;
use craft\gql\interfaces\Element;
use GraphQL\Type\Definition\InterfaceType;
use GraphQL\Type\Definition\Type;

class ResourceInterface extends Element
{
    public static function getTypeGenerator(): string
    {
        return ResourceType::class;
    }

    public static function getType($fields = null): Type
    {
        if ($type = GqlEntityRegistry::getEntity(self::getName())) {
            return $type;
        }

        $type = GqlEntityRegistry::createEntity(self::getName(), new InterfaceType([
            'name' => static::getName(),
            'fields' => self::class . '::getFieldDefinitions',
            'description' => 'This is the interface implemented by all resources.',
            'resolveType' => self::class . '::resolveElementTypeName',
        ]));

        ResourceType::generateTypes();

        return $type;
    }

    public static function getName(): string
    {
        return 'BookedResourceInterface';
    }

    public static function getFieldDefinitions(): array
    {
        return Craft::$app->getGql()->prepareFieldDefinitions(array_merge(
            parent::getFieldDefinitions(),
            [
                'quantity' => [
                    'name' => 'quantity',
                    'type' => Type::int(),
                    'description' => 'The number of identical units in the pool.',
                ],
                'locationId' => [
                    'name' => 'locationId',
                    'type' => Type::int(),
                    'description' => 'The location ID, or null when the resource is not tied to a location.',
                ],
            ]
        ), self::getName());
    }
}
