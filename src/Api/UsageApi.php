<?php

declare(strict_types=1);

namespace Purpleume\Api;

use Purpleume\Exception\ValidationException;
use Purpleume\RequestOptions;

final class UsageApi
{
    /**
     * @param \Closure(Call): mixed $send
     *
     * @internal
     */
    public function __construct(private readonly \Closure $send)
    {
    }

    /**
     * Usage of the project between two dates.
     *
     * @param string               $from        inclusive start date (UTC), `2026-11-01`
     * @param string               $to          inclusive end date (UTC); at most 92 days after `from`
     * @param 'day'|'month'|null   $granularity
     * @param string|null          $region      omit to sum all regions
     *
     * @return array<string, mixed>
     */
    public function get(string $from, string $to, ?string $granularity = null, ?string $region = null, ?RequestOptions $options = null): array
    {
        if ($from === '' || $to === '') {
            throw new ValidationException('from', 'from and to are required (YYYY-MM-DD)');
        }

        return Result::object(($this->send)(new Call('GET', '/v1/usage', ['from' => $from, 'to' => $to, 'granularity' => $granularity, 'region' => $region], options: $options)), 'GET /v1/usage');
    }
}
