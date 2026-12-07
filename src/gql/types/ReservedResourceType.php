<?php

namespace anvildev\booked\gql\types;

use craft\gql\base\ObjectType;
use craft\gql\GqlEntityRegistry;
use GraphQL\Type\Definition\Type;

class ReservedResourceType extends ObjectType
{
    public static function getType(): Type
    {
        return GqlEntityRegistry::getOrCreate(self::getName(), fn() => new self([
            'name' => self::getName(),
            'description' => 'A resource that a reservation holds',
            'fields' => [
                'id' => ['type' => Type::nonNull(Type::int()), 'description' => 'The resource ID'],
                'title' => ['type' => Type::string(), 'description' => 'The resource title'],
                'quantity' => ['type' => Type::nonNull(Type::int()), 'description' => 'The number of units held'],
            ],
        ]));
    }

    public static function getName(): string
    {
        return 'BookedReservedResource';
    }
}
