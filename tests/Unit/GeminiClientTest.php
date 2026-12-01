<?php

namespace Tests\Unit;

use App\Services\GeminiClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GeminiClientTest extends TestCase
{
    private function keys(?string $k1 = 'key-one', ?string $k2 = null, ?string $k3 = null): void
    {
        // Everything these tests count or compare is pinned, so a developer's own GEMINI_* values in .env cannot change the result.
        config(['services.gemini.key_1' => $k1, 'services.gemini.key_2' => $k2, 'services.gemini.key_3' => $k3, 'services.gemini.model' => 'gemini-3.6-flash',
            'services.gemini.fallback_model' => '', 'services.gemini.thinking_level' => 'minimal', 'services.gemini.timeout' => 30,
            'services.gemini.retries' => 1, 'services.gemini.budget' => 75]);
        $level = new \ReflectionProperty(GeminiClient::class, 'level');
        $level->setAccessible(true);
        $level->setValue(null, null);
    }

    private function ok(array $parts): \GuzzleHttp\Promise\PromiseInterface
    {
        return Http::response(['candidates' => [['content' => ['parts' => $parts]]]]);
    }

    public function test_call_without_schema_sends_no_schema_fields(): void
    {
        $this->keys();
        Http::fake(['*' => $this->ok([['text' => 'hello']])]);

        $this->assertSame('hello', (new GeminiClient())->call('hi', 100));

        Http::assertSent(function (Request $r) {
            $cfg = $r->data()['generationConfig'];
            return !isset($cfg['responseJsonSchema']) && !isset($cfg['responseMimeType']) && $cfg['maxOutputTokens'] === 100;
        });
    }

    public function test_call_with_schema_sends_json_mode_and_schema(): void
    {
        $this->keys();
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]];
        Http::fake(['*' => $this->ok([['text' => '{"a":"b"}']])]);

        $this->assertSame('{"a":"b"}', (new GeminiClient())->call('hi', 100, $schema));

        Http::assertSent(function (Request $r) use ($schema) {
            $cfg = $r->data()['generationConfig'];
            return $cfg['responseMimeType'] === 'application/json' && $cfg['responseJsonSchema'] === $schema
                && $cfg['thinkingConfig'] === ['thinkingLevel' => 'minimal'];
        });
    }

    public function test_key_travels_in_header_never_in_url(): void
    {
        $this->keys('secret-key-123');
        Http::fake(['*' => $this->ok([['text' => 'x']])]);

        (new GeminiClient())->call('hi');

        Http::assertSent(fn (Request $r) => $r->hasHeader('x-goog-api-key', 'secret-key-123')
            && !str_contains($r->url(), 'secret-key-123')
            && str_contains($r->url(), 'gemini-3.6-flash:generateContent'));
    }

    public function test_thought_parts_are_dropped_and_text_parts_joined(): void
    {
        $this->keys();
        Http::fake(['*' => $this->ok([['text' => 'internal reasoning', 'thought' => true], ['text' => '{"a":'], ['text' => '1}']])]);

        $this->assertSame('{"a":1}', (new GeminiClient())->call('hi'));
    }

    public function test_rate_limited_or_rejected_key_rotates_to_the_next_key(): void
    {
        $this->keys('k1', 'k2', 'k3');
        Http::fake(['*' => Http::sequence()
            ->push(['error' => ['message' => 'quota']], 429)
            ->push(['error' => ['message' => 'bad key']], 403)
            ->push(['candidates' => [['content' => ['parts' => [['text' => 'third']]]]]])]);

        $this->assertSame('third', (new GeminiClient())->call('hi'));
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => $r->hasHeader('x-goog-api-key', 'k3'));
    }

    public function test_request_shape_error_stops_without_trying_other_keys(): void
    {
        $this->keys('k1', 'k2');
        Http::fake(['*' => Http::response(['error' => ['message' => 'bad schema']], 400)]);

        $this->assertNull((new GeminiClient())->call('hi'));
        Http::assertSentCount(1);
    }

    public function test_upstream_5xx_returns_null(): void
    {
        $this->keys();
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->assertNull((new GeminiClient())->call('hi'));
    }

    public function test_network_exception_rotates_then_gives_up_with_null(): void
    {
        $this->keys('k1', 'k2');
        $attempts = 0;
        Http::fake(['*' => function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('timeout');
        }]);

        config(['services.gemini.retries' => 0]);
        $this->assertNull((new GeminiClient())->call('hi'));
        $this->assertSame(2, $attempts);
    }

    public function test_a_dropped_connection_is_retried_a_bounded_number_of_times_per_key(): void
    {
        $this->keys('k1', 'k2');
        $attempts = 0;
        Http::fake(['*' => function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('timeout');
        }]);

        config(['services.gemini.retries' => 1]);
        $this->assertNull((new GeminiClient())->call('hi'));
        $this->assertSame(4, $attempts); // 2 keys x (1 try + 1 retry), never unbounded

        config(['services.gemini.retries' => 99]);
        $attempts = 0;
        (new GeminiClient())->call('hi');
        $this->assertSame(6, $attempts); // retries are capped at 2
    }

    public function test_a_500_is_not_retried(): void
    {
        $this->keys('k1');
        Http::fake(['*' => Http::response('down', 500)]);
        config(['services.gemini.retries' => 2]);
        $this->assertNull((new GeminiClient())->call('hi'));
        Http::assertSentCount(1);
    }

    public function test_empty_or_blocked_response_returns_null(): void
    {
        $this->keys();
        Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'SAFETY']]])]);

        $this->assertNull((new GeminiClient())->call('hi'));
    }

    public function test_no_configured_keys_returns_null_without_any_request(): void
    {
        $this->keys(null, '', null);
        Http::fake();

        $this->assertNull((new GeminiClient())->call('hi'));
        Http::assertNothingSent();
    }

    public function test_model_comes_only_from_config(): void
    {
        $this->keys();
        config(['services.gemini.model' => 'model-from-env']);
        Http::fake(['*' => $this->ok([['text' => 'ok']])]);

        (new GeminiClient())->call('hi');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/models/model-from-env:generateContent'));
    }

    public function test_the_model_that_answered_is_recorded_and_cleared_on_failure(): void
    {
        $this->keys();
        config(['services.gemini.model' => 'primary-m', 'services.gemini.fallback_model' => 'backup-m']);
        $client = new GeminiClient();

        $mode = 'primary_ok';
        Http::fake(['*' => function (Request $r) use (&$mode) {
            return match (true) {
                $mode === 'primary_ok'                                  => $this->ok([['text' => 'hello']]),
                $mode === 'backup_only' && str_contains($r->url(), 'backup-m') => $this->ok([['text' => 'from backup']]),
                default                                                 => Http::response('boom', 500),
            };
        }]);

        $client->call('hi');
        $this->assertSame('primary-m', $client->lastModel);

        $mode = 'backup_only';
        $this->assertSame('from backup', $client->call('hi'));
        $this->assertSame('backup-m', $client->lastModel);

        $mode = 'down';
        $this->assertNull($client->call('hi'));
        $this->assertNull($client->lastModel);
    }

    public function test_a_model_that_refuses_the_thinking_level_is_retried_one_level_lower(): void
    {
        $this->keys();
        Http::fake(['*' => Http::sequence()->push(['error' => ['message' => 'Thinking level MINIMAL is not supported for this model.']], 400)->push(['candidates' => [['content' => ['parts' => [['text' => 'fine']]]]]], 200)]);

        $this->assertSame('fine', (new GeminiClient())->call('hi', 100));

        $levels = [];
        Http::assertSentCount(2);
        Http::assertSent(function (Request $r) use (&$levels) { $levels[] = $r->data()['generationConfig']['thinkingConfig']['thinkingLevel'] ?? 'none'; return true; });
        $this->assertSame(['minimal', 'low'], $levels);

        $p = new \ReflectionProperty(GeminiClient::class, 'level');
        $p->setAccessible(true);
        $p->setValue(null, null);
    }
}
