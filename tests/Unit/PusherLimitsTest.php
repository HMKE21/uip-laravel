<?php

namespace Tests\Unit;

use App\Services\Realtime\PusherLimits as L;
use PHPUnit\Framework\TestCase;

/** حدود Pusher Channels (pure: من غير DB ولا cache ولا config) — خطة Pusher بند 11. */
class PusherLimitsTest extends TestCase
{
    public function test_channel_names_pusher_accepts(): void
    {
        $this->assertNull(L::channelProblem('private-meeting.0b3c9f2e-1a2b-4c3d-8e4f-123456789abc.inbox.user-5'));
        $this->assertNull(L::channelProblem('presence-meeting.0b3c9f2e-1a2b-4c3d-8e4f-123456789abc'));
        $this->assertNull(L::channelProblem('private-t5.App.Models.User.12'));
        $this->assertNull(L::channelProblem('realtime-health'));
    }

    public function test_channel_names_pusher_rejects(): void
    {
        $this->assertSame('invalid_chars', L::channelProblem('private-meeting.x.inbox.user:5')); // ':' ممنوعة
        $this->assertSame('invalid_chars', L::channelProblem('private-room name'));
        $this->assertSame('invalid_chars', L::channelProblem('private-غرفة'));
        $this->assertSame('empty', L::channelProblem(''));
        $this->assertSame('too_long', L::channelProblem(str_repeat('a', 165)));
        $this->assertNull(L::channelProblem(str_repeat('a', 164)));
    }

    public function test_inspect_drops_bad_and_duplicate_channels_but_sends_the_rest(): void
    {
        $r = L::inspect(['private-a', 'private-a', 'private-bad:name'], 'x.event', ['k' => 1]);

        $this->assertFalse($r['skip']);
        $this->assertSame([['private-a']], $r['chunks']);
        $this->assertSame(['private-bad:name' => 'invalid_chars'], $r['rejected']);
    }

    public function test_inspect_splits_more_than_100_channels(): void
    {
        $channels = [];
        for ($i = 0; $i < 250; $i++) {
            $channels[] = 'private-c' . $i;
        }

        $r = L::inspect($channels, 'x', []);

        $this->assertFalse($r['skip']);
        $this->assertSame([100, 100, 50], array_map('count', $r['chunks']));
    }

    public function test_inspect_skips_oversized_payload(): void
    {
        $r = L::inspect(['private-a'], 'x', ['blob' => str_repeat('a', 10300)]);

        $this->assertTrue($r['skip']);
        $this->assertSame('payload_too_large', $r['reason']);
        $this->assertSame([], $r['chunks']);
    }

    public function test_inspect_ignores_internal_socket_key_when_measuring(): void
    {
        $r = L::inspect(['private-a'], 'x', ['socket' => str_repeat('a', 20000), 'ok' => 1]);

        $this->assertFalse($r['skip']);
        $this->assertSame(strlen('{"ok":1}'), $r['bytes']);
    }

    public function test_inspect_skips_long_event_name_and_no_valid_channels(): void
    {
        $this->assertSame('event_name_too_long', L::inspect(['private-a'], str_repeat('e', 201), [])['reason']);
        $this->assertSame('no_valid_channels', L::inspect(['private-a:b'], 'x', [])['reason']);
        $this->assertSame('no_channels', L::inspect([], 'x', [])['reason']);
    }

    public function test_inspect_honours_custom_limits(): void
    {
        $r = L::inspect(['private-a', 'private-b', 'private-c'], 'x', [], ['max_channels' => 2]);

        $this->assertSame([2, 1], array_map('count', $r['chunks']));
    }

    public function test_client_error_classification(): void
    {
        $this->assertTrue(L::isClientError(new \Exception('x', 413)));
        $this->assertTrue(L::isClientError(new \Exception('x', 400)));
        $this->assertTrue(L::isClientError(new \Exception('wrapper', 0, new \Exception('The data content of this event exceeds the allowed maximum (10240 bytes).'))));
        $this->assertFalse(L::isClientError(new \Exception('Connection refused', 0)));
        $this->assertFalse(L::isClientError(new \Exception('Internal Server Error', 500)));
    }

    public function test_presence_data_is_trimmed_to_the_limit_without_touching_identity(): void
    {
        $data = [
            'user_id'   => 'user:5',
            'user_info' => ['id' => 'user:5', 'name' => str_repeat('م', 3000), 'role' => 'host', 'is_guest' => false],
        ];

        $fit = L::fitPresenceData($data);

        $this->assertLessThanOrEqual(1024, strlen(json_encode($fit, JSON_UNESCAPED_SLASHES)));
        $this->assertSame('user:5', $fit['user_id']);
        $this->assertSame('user:5', $fit['user_info']['id']);
        $this->assertSame('host', $fit['user_info']['role']);
        $this->assertFalse($fit['user_info']['is_guest']);
    }

    public function test_small_presence_data_is_left_alone(): void
    {
        $data = ['user_id' => 'guest:1', 'user_info' => ['id' => 'guest:1', 'name' => 'Ahmed', 'role' => 'guest', 'is_guest' => true]];

        $this->assertSame($data, L::fitPresenceData($data));
    }
}
