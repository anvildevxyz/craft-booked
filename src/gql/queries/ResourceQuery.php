<?php

namespace anvildev\booked\gql\queries;

use anvildev\booked\gql\arguments\elements\ResourceArguments;
use anvildev\booked\gql\interfaces\elements\ResourceInterface;
use anvildev\booked\gql\resolvers\elements\ResourceResolver;
use craft\gql\base\Query;
use craft\helpers\Gql as GqlHelper;
use GraphQL\Type\Definition\Type;

class ResourceQuery extends Query
{
    public static function getQueries(bool $checkToken = true): array
    {
        if ($checkToken && !GqlHelper::canSchema('bookedResources', 'read')) {
            return [];
        }

        return [
            'bookedResources' => [
                'type' => Type::listOf(ResourceInterface::getType()),
                'args' => ResourceArguments::getArguments(),
                'resolve' => ResourceResolver::class . '::resolve',
                'description' => 'Query Booked resources.',
            ],
            'bookedResource' => [
                'type' => ResourceInterface::getType(),
                'args' => ResourceArguments::getArguments(),
                'resolve' => ResourceResolver::class . '::resolveOne',
                'description' => 'Query a single Booked resource.',
            ],
            'bookedResourceCount' => [
                'type' => Type::nonNull(Type::int()),
                'args' => ResourceArguments::getArguments(),
                'resolve' => ResourceResolver::class . '::resolveCount',
                'description' => 'Returns the count of Booked resources.',
            ],
        ];
    }
}
