<?php

namespace App\Services\PushNotifications;

/**
 * A generic push payload. By design it only ever carries a title, a body
 * with category counts, and a click target — never amounts, names, or any
 * other household detail (the lock screen is not a private place).
 */
final class PushPayload
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly string $url,
        public readonly string $tag,
        public readonly array $data = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'tag' => $this->tag,
            'data' => array_merge($this->data, ['url' => $this->url]),
        ];
    }
}
