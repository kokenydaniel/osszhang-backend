<?php

namespace Tests\Unit;

use App\Integrations\OpenAI\OpenAiChatClient;
use PHPUnit\Framework\TestCase;

class OpenAiChatClientTest extends TestCase
{
    public function test_newer_models_do_not_support_custom_temperature(): void
    {
        // Live failure 2026-12-15: gpt-6-luna returned 400 for
        // temperature=0 ("Only the default (1) value is supported").
        $this->assertFalse(OpenAiChatClient::supportsCustomTemperature('gpt-6-luna'));
        $this->assertFalse(OpenAiChatClient::supportsCustomTemperature('gpt-5-mini'));
        $this->assertFalse(OpenAiChatClient::supportsCustomTemperature('o4-mini'));
    }

    public function test_older_models_support_custom_temperature(): void
    {
        $this->assertTrue(OpenAiChatClient::supportsCustomTemperature('gpt-4o-mini'));
        $this->assertTrue(OpenAiChatClient::supportsCustomTemperature('gpt-4.1-mini'));
    }
}
