<?php

declare(strict_types=1);

namespace Purpleume\Tests\Support;

use Purpleume\PurpleumeClient;

/**
 * A client that records the waits between retries instead of sleeping.
 */
final class RecordingClient extends PurpleumeClient
{
    /** @var list<int> */
    public array $waits = [];

    protected function sleepMs(int $ms): void
    {
        $this->waits[] = $ms;
    }
}
