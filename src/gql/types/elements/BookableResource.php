<?php

namespace anvildev\booked\gql\types\elements;

use anvildev\booked\gql\interfaces\elements\ResourceInterface;
use craft\gql\base\ObjectType;

class BookableResource extends ObjectType
{
    public function __construct(array $config)
    {
        $config['interfaces'] = array_merge(
            [ResourceInterface::getType()],
            $config['interfaces'] ?? [],
        );

        parent::__construct($config);
    }
}
