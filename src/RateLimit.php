<?php
declare(strict_types=1);
namespace CommitAtlas;

final class RateLimit extends \RuntimeException
{
    public function __construct(public readonly int $retryAt, string $message = 'GitHub rate limit; preserving checkpoint', public readonly string $resource = 'graphql')
    {
        parent::__construct($message);
    }
}
