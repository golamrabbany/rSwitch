<?php

namespace Tests\Feature\FreeSwitch;

use App\Services\FreeSwitch\EslClient;
use PHPUnit\Framework\TestCase;

/**
 * FreeSWITCH percent-encodes ESL header values. A literal '+' must survive
 * decoding: urldecode() turned the auth reply "+OK accepted" into " OK accepted",
 * so every provisioning call reported "authentication rejected".
 */
class EslClientTest extends TestCase
{
    public function test_plus_in_reply_text_survives_decoding(): void
    {
        $headers = EslClient::parseHeaders("Content-Type: command/reply\nReply-Text: +OK accepted\n");

        $this->assertSame('+OK accepted', $headers['Reply-Text']);
        $this->assertSame('command/reply', $headers['Content-Type']);
    }

    public function test_percent_encoding_is_decoded(): void
    {
        $headers = EslClient::parseHeaders("Caller-Caller-ID-Name: Rahim%20Desk%2B1\n");

        $this->assertSame('Rahim Desk+1', $headers['Caller-Caller-ID-Name']);
    }

    public function test_value_containing_a_colon_is_kept_whole(): void
    {
        $headers = EslClient::parseHeaders("Reply-Text: -ERR no reply: timeout\n");

        $this->assertSame('-ERR no reply: timeout', $headers['Reply-Text']);
    }
}
