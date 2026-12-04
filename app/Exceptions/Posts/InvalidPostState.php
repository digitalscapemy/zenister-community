<?php

namespace App\Exceptions\Posts;

/**
 * The post or target is not in a status that allows the action (409).
 */
class InvalidPostState extends PostException
{
    public function errorCode(): string
    {
        return 'invalid_state';
    }
}
