<?php
declare(strict_types=1);

namespace CommitAtlas;

interface GitHubApi
{
    public function github(string $path, ?array $body = null): array;
}
