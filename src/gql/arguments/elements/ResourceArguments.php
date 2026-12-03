<?php

namespace anvildev\booked\gql\arguments\elements;

use craft\gql\base\ElementArguments;
use GraphQL\Type\Definition\Type;

class ResourceArguments extends ElementArguments
{
    public static function getArguments(): array
    {
        return array_merge(parent::getArguments(), [
            'locationId' => ['name' => 'locationId', 'type' => Type::listOf(Type::int()), 'description' => 'Filter by location ID.'],
        ]);
    }
}
