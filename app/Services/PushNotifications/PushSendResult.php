<?php

namespace App\Services\PushNotifications;

final class PushSendResult
{
    public function __construct(
        public readonly int $sent = 0,
        public readonly int $failed = 0,
        public readonly int $pruned = 0,
    ) {}

    public function attempted(): int
    {
        return $this->sent + $this->failed;
    }
}
