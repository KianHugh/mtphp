<?php
declare(strict_types=1);

/**
 * Mtphp\Ai 组件测试（零依赖；用假传输离线验证，无需真实网络）
 * 运行：php8 tests/run.php AiTest
 */

require_once __DIR__ . '/bootstrap.php';

use Mtphp\Testing\Assert;
use Mtphp\Testing\TestCase;
use Mtphp\Http\Client;
use Mtphp\Ai\Gateway;
use Mtphp\Ai\Embeddings;
use Mtphp\Ai\Similarity;
use Mtphp\Ai\ArrayVectorStore;
use Mtphp\Ai\FileVectorStore;
use Mtphp\Ai\ToolRegistry;
use Mtphp\Ai\Agent;
use Mtphp\Ai\Manager;
use Mtphp\Ai\AiException;
use Mtphp\Ai\SemanticCache;
use Mtphp\Ai\FallbackGateway;

/**
 * 暴露受保护的 SSE 解析方法，便于单测。
 */
class TestGateway extends Gateway
{
    public function feedSse(string &$buffer, string &$full, string $chunk, callable $onToken, bool $done = false): void
    {
        $this->refFeedSse($buffer, $full, $chunk, $onToken, $done);
    }
}

/**
 * 脚本化网关：按预设逐次返回，用于测试 Agent 工具循环（不触网）。
 */
class ScriptedGateway extends Gateway
{
    /** @var list<array<string,mixed>> */
    private array $script;
    private int $i = 0;

    /** @param list<array<string,mixed>> $script */
    public function __construct(array $script)
    {
        $this->script = $script;
    }

    public function chat(array $messages, array $params = []): array
    {
        $r = $this->script[$this->i] ?? ['role' => 'assistant', 'content' => ''];
        $this->i++;
        return $r;
    }
}

class AiTest extends TestCase
{
    /**
     * 用假传输构造 Gateway，返回指定的 HTTP 响应体。
     */
    private function fakeGateway(string $body, int $status = 200): Gateway
    {
        $client = new Client();
        $client->setTransport(static function (string $method, string $url, array $opts) use ($body, $status): array {
            return [$status, [], $body];
        });
        return new Gateway('https://example.com/v1', 'test-key', 'test-model', [], $client);
    }

    public function testChatParsesAssistantMessage(): void
    {
        $body = json_encode([
            'choices' => [['message' => ['role' => 'assistant', 'content' => '你好，我是助手']]],
        ]);
        $gw  = $this->fakeGateway($body);
        $msg = $gw->chat([['role' => 'user', 'content' => 'hi']]);
        Assert::assertEquals('你好，我是助手', $msg['content']);
    }

    public function testChatThrowsOnHttpError(): void
    {
        $gw = $this->fakeGateway('{"error":"bad"}', 401);
        $thrown = false;
        try {
            $gw->chat([['role' => 'user', 'content' => 'hi']]);
        } catch (AiException $e) {
            $thrown = true;
            Assert::assertEquals(401, $e->getStatus());
        }
        Assert::assertTrue($thrown, '应抛出 AiException');
    }

    public function testEmbedReturnsVectors(): void
    {
        $body = json_encode([
            'data' => [
                ['embedding' => [0.1, 0.2, 0.3]],
                ['embedding' => [0.4, 0.5, 0.6]],
            ],
        ]);
        $gw      = $this->fakeGateway($body);
        $vectors = $gw->embed(['文本A', '文本B']);
        Assert::assertTrue(is_array($vectors), 'embed 批量应返回数组');
        Assert::assertSame(2, count($vectors));
        Assert::assertSame([0.1, 0.2, 0.3], $vectors[0]);
    }

    public function testStructuredParsesJson(): void
    {
        $body = json_encode([
            'choices' => [['message' => ['role' => 'assistant', 'content' => '{"name":"张三","age":18}']]],
        ]);
        $gw   = $this->fakeGateway($body);
        $data = $gw->structured(
            [['role' => 'user', 'content' => '提取']],
            ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]
        );
        Assert::assertEquals('张三', $data['name']);
        Assert::assertEquals(18, $data['age']);
    }

    public function testStreamSseParsing(): void
    {
        $gw = new TestGateway('https://example.com/v1', 'k', 'm');
        $buffer = '';
        $full   = '';
        $tokens = [];
        $sse = "data: {\"choices\":[{\"delta\":{\"content\":\"你\"}}]}\n"
            . "data: {\"choices\":[{\"delta\":{\"content\":\"好\"}}]}\n"
            . "data: [DONE]\n";
        $gw->feedSse($buffer, $full, $sse, static function (string $t) use (&$tokens): void {
            $tokens[] = $t;
        });
        Assert::assertEquals(['你', '好'], $tokens);
        Assert::assertEquals('你好', $full);
    }

    public function testSimilarity(): void
    {
        Assert::assertEquals(1.0, Similarity::cosine([1.0, 0.0], [1.0, 0.0]));
        Assert::assertEquals(0.0, Similarity::cosine([1.0, 0.0], [0.0, 1.0]));
        $s = Similarity::cosine([1, 2, 3], [1, 2, 3]);
        Assert::assertTrue($s > 0.99);
    }

    public function testArrayVectorStoreSearch(): void
    {
        $store = new ArrayVectorStore();
        $store->upsert('a', [1.0, 0.0, 0.0], ['text' => '苹果']);
        $store->upsert('b', [0.0, 1.0, 0.0], ['text' => '香蕉']);
        $hits = $store->search([0.9, 0.1, 0.0], 1, 0.0);
        Assert::assertSame(1, count($hits));
        Assert::assertEquals('a', $hits[0]['id']);
    }

    public function testAgentToolLoop(): void
    {
        $toolRan = false;
        $registry = new ToolRegistry();
        $registry->registerCallable('get_order', '获取订单', [
            'type'       => 'object',
            'properties' => ['id' => ['type' => 'integer']],
        ], static function (array $args) use (&$toolRan): string {
            $toolRan = true;
            return '订单' . ($args['id'] ?? 0) . '状态：已发货';
        });

        $script = [
            [
                'role'      => 'assistant',
                'content'   => '',
                'tool_calls' => [[
                    'id'       => 'call_1',
                    'type'     => 'function',
                    'function' => ['name' => 'get_order', 'arguments' => '{"id":123}'],
                ]],
            ],
            ['role' => 'assistant', 'content' => '订单123已发货'],
        ];
        $agent  = new Agent(new ScriptedGateway($script), $registry);
        $answer = $agent->run('订单123什么状态');
        Assert::assertTrue($toolRan, '工具应被执行');
        Assert::assertEquals('订单123已发货', $answer);
    }

    public function testManagerDefaultsAndVectorStore(): void
    {
        $mgr = new Manager([]);
        Assert::assertEquals('openai', $mgr->config()['default']);
        // 默认 vector_store.driver = file → FileVectorStore
        $store = $mgr->vectorStore();
        Assert::assertTrue($store instanceof FileVectorStore, '默认应为 FileVectorStore');

        // 显式指定 array 驱动 → ArrayVectorStore
        $mgr2 = new Manager(['vector_store' => ['driver' => 'array']]);
        Assert::assertTrue($mgr2->vectorStore() instanceof ArrayVectorStore, 'array 驱动应为 ArrayVectorStore');
    }

    public function testEmbeddingsWrapper(): void
    {
        $body = json_encode(['data' => [['embedding' => [0.1, 0.2]]]]);
        $gw   = $this->fakeGateway($body);
        $emb  = new Embeddings($gw, 'emb-model');
        $vec  = $emb->embed('hello');
        Assert::assertEquals([0.1, 0.2], $vec);
    }

    /**
     * 验证 Gateway::embed 在超过供应商 batch_size 时自动拆分为多次请求，
     * 且结果按输入顺序合并（修复 dashscope 单次 batch ≤ 10 的限制）。
     */
    public function testEmbedBatchSplitRespectsLimit(): void
    {
        $calls = 0;
        $client = new Client();
        // 假传输：从 input 文本（"t12"）解析全局序号作为向量分量，验证跨分块顺序保持
        $client->setTransport(static function (string $method, string $url, array $opts) use (&$calls): array {
            $calls++;
            $body   = json_decode((string) ($opts[CURLOPT_POSTFIELDS] ?? ''), true);
            $inputs = $body['input'] ?? [];
            $data   = ['data' => []];
            foreach ($inputs as $txt) {
                $idx  = (int) substr((string) $txt, 1); // "t12" -> 12
                $data['data'][] = ['embedding' => [(float) $idx + 0.5, 0.0]];
            }
            return [200, [], json_encode($data)];
        });

        $gw     = new Gateway('https://example.com/v1', 'k', 'm', [], $client);
        $items  = array_map(static fn (int $i): string => 't' . $i, range(0, 26)); // 27 条
        $vectors = $gw->embed($items, null, 10);

        Assert::assertSame(3, $calls, '27 条按 batch_size=10 应拆成 3 次请求（10+10+7）');
        Assert::assertSame(27, count($vectors), '应返回 27 个向量');
        // 顺序保持：首个向量首元素 0.5，末个 26.5（i+0.5 经 JSON 往返仍为 float）
        Assert::assertSame(0.5, $vectors[0][0]);
        Assert::assertSame(26.5, $vectors[26][0]);

        // 不超过上限时不应拆分
        $calls2 = 0;
        $client2 = new Client();
        $client2->setTransport(static function (string $m, string $u, array $o) use (&$calls2): array {
            $calls2++;
            $b = json_decode((string) ($o[CURLOPT_POSTFIELDS] ?? ''), true);
            $n = count($b['input'] ?? []);
            $d = ['data' => []];
            for ($i = 0; $i < $n; $i++) {
                $d['data'][] = ['embedding' => [(float) $i]];
            }
            return [200, [], json_encode($d)];
        });
        $gw2 = new Gateway('https://example.com/v1', 'k', 'm', [], $client2);
        $gw2->embed(array_map(static fn (int $i): string => 'x' . $i, range(0, 4)), null, 10);
        Assert::assertSame(1, $calls2, '5 条 ≤ batch_size 不应拆分');
    }

    /**
     * 验证网关默认开启 TLS 校验，且 verify_ssl=false 时能关闭（透传到 curl 选项）。
     */
    public function testGatewayAppliesTlsVerification(): void
    {
        $captured = [];
        $mk = static function (bool $verify) use (&$captured): Gateway {
            $client = new Client();
            $client->setTransport(static function (string $m, string $u, array $opts) use (&$captured): array {
                $captured = $opts;
                return [200, [], json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok']]]])];
            });
            return new Gateway('https://example.com/v1', 'k', 'm', [], $client, ['verify_ssl' => $verify]);
        };

        $mk(true)->chat([['role' => 'user', 'content' => 'hi']]);
        Assert::assertSame(true, ($captured[CURLOPT_SSL_VERIFYPEER] ?? null), '默认/true 应开启 TLS 校验');
        Assert::assertSame(2, ($captured[CURLOPT_SSL_VERIFYHOST] ?? null));

        $mk(false)->chat([['role' => 'user', 'content' => 'hi']]);
        Assert::assertSame(false, ($captured[CURLOPT_SSL_VERIFYPEER] ?? null), 'verify_ssl=false 应关闭 TLS 校验');
        Assert::assertSame(0, ($captured[CURLOPT_SSL_VERIFYHOST] ?? null));
    }

    /**
     * 验证对 5xx / 429 按指数退避自动重试，最终成功。
     */
    public function testGatewayRetriesOnServerError(): void
    {
        $calls = 0;
        $client = new Client();
        $client->setTransport(static function (string $m, string $u, array $o) use (&$calls): array {
            $calls++;
            $status = $calls <= 2 ? 503 : 200;
            $body   = $status === 200
                ? json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => 'ok']]]])
                : '{"error":"unavailable"}';
            return [$status, [], $body];
        });
        $gw = new Gateway('https://example.com/v1', 'k', 'm', [], $client, [
            'max_retries'         => 2,
            'retry_base_delay_ms' => 0,
        ]);
        $msg = $gw->chat([['role' => 'user', 'content' => 'hi']]);
        Assert::assertEquals('ok', $msg['content']);
        Assert::assertSame(3, $calls, '503×2 + 200 = 共 3 次请求（退避重试生效）');
    }

    /**
     * 验证 4xx 客户端错误（如 401）不重试，直接抛出。
     */
    public function testGatewayDoesNotRetryOnClientError(): void
    {
        $calls = 0;
        $client = new Client();
        $client->setTransport(static function (string $m, string $u, array $o) use (&$calls): array {
            $calls++;
            return [401, [], '{"error":"unauthorized"}'];
        });
        $gw = new Gateway('https://example.com/v1', 'k', 'm', [], $client, ['max_retries' => 2]);
        $thrown = null;
        try {
            $gw->chat([['role' => 'user', 'content' => 'hi']]);
        } catch (AiException $e) {
            $thrown = $e;
        }
        Assert::assertNotNull($thrown, '应抛出 AiException');
        Assert::assertSame(1, $calls, '4xx 不应重试');
    }

    /**
     * 验证网关回收 chat 的 token 用量（usage）。
     */
    public function testGatewayRecoversUsage(): void
    {
        $body = json_encode([
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'hi']]],
            'usage'   => ['prompt_tokens' => 5, 'completion_tokens' => 2, 'total_tokens' => 7],
        ]);
        $gw = $this->fakeGateway($body);
        $gw->chat([['role' => 'user', 'content' => 'hi']]);
        $usage = $gw->getLastUsage();
        Assert::assertTrue(is_array($usage), 'usage 应为数组');
        Assert::assertSame(7, $usage['total_tokens'] ?? null);
    }

    /**
     * 验证可注入日志器（callable）在请求成功/失败时收到回调。
     */
    public function testGatewayCallsInjectedLogger(): void
    {
        $logs = [];
        $logger = static function (string $level, string $message, array $context = []) use (&$logs): void {
            $logs[] = $level;
        };
        // 失败场景（401）→ 应记录 error
        $client = new Client();
        $client->setTransport(static fn (string $m, string $u, array $o): array => [401, [], '{}']);
        $gw = (new Gateway('https://example.com/v1', 'k', 'm', [], $client))->setLogger($logger);
        try {
            $gw->chat([['role' => 'user', 'content' => 'hi']]);
        } catch (AiException $e) {
        }
        Assert::assertTrue(in_array('error', $logs, true), '失败时应回调 logger 记录 error');
    }

    public function testManagerConvenienceMethods(): void
    {
        // summarize / translate：模型返回固定摘要文本
        $gwSum = $this->fakeGateway(json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => '摘要结果']]]]));
        $mgr   = (new Manager([]))->withProvider($gwSum);
        Assert::assertEquals('摘要结果', $mgr->summarize('一段长文本'), 'summarize 应返回模型输出');
        Assert::assertEquals('摘要结果', $mgr->translate('hello', '中文'), 'translate 应返回模型输出');

        // classify：模型返回某个标签原文
        $gwCls = $this->fakeGateway(json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => '正面']]]]));
        $mgrC  = (new Manager([]))->withProvider($gwCls);
        Assert::assertEquals('正面', $mgrC->classify('服务很好', ['正面', '负面']), 'classify 应归到给定标签');

        // extract 走 structured：返回 JSON 对象
        $gwExt = $this->fakeGateway(json_encode(['choices' => [['message' => ['role' => 'assistant', 'content' => '{"name":"张三","age":18}']]]]));
        $mgrE  = (new Manager([]))->withProvider($gwExt);
        $data  = $mgrE->extract('提取', ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]);
        Assert::assertEquals('张三', $data['name']);
        Assert::assertEquals(18, $data['age']);
    }
}

/**
 * 内存缓存（仅实现 get/set/delete/clear，其余由 AbstractCache trait 提供），用于 Embeddings 缓存测试。
 */
class TestArrayCache implements \Mtphp\Cache\CacheInterface
{
    use \Mtphp\Cache\AbstractCache;

    /** @var array<string,mixed> */
    private array $data = [];

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        $this->data[$key] = $value;
        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->data[$key]);
        return true;
    }

    public function clear(): bool
    {
        $this->data = [];
        return true;
    }
}

/**
 * 脚本化向量化网关：记录 embed 调用次数，返回由文本长度派生的假向量（用于验证缓存是否跳过 API）。
 */
class ScriptedEmbedGateway extends Gateway
{
    public int $calls = 0;

    public function embed($input, ?string $model = null, ?int $batchSize = null)
    {
        $this->calls++;
        $items = is_array($input) ? $input : [$input];
        $out   = [];
        foreach ($items as $t) {
            $out[] = [(float) mb_strlen((string) $t), 0.0];
        }
        return is_array($input) ? $out : ($out[0] ?? []);
    }
}

/**
 * 语义缓存测试网关：embed 返回固定向量，chat 返回固定文本。
 */
class SemanticTestGateway extends Gateway
{
    public function embed($input, ?string $model = null, ?int $batchSize = null)
    {
        $items = is_array($input) ? $input : [$input];
        $out   = [];
        foreach ($items as $t) {
            $out[] = [1.0, 0.0, 0.0];
        }
        return is_array($input) ? $out : ($out[0] ?? []);
    }

    public function chat(array $messages, array $params = []): array
    {
        return ['role' => 'assistant', 'content' => 'fresh answer'];
    }
}

/**
 * 记录最近一次 chat 收到的消息，用于验证 Agent 多轮记忆。
 */
class RecordingGateway extends Gateway
{
    /** @var list<array{role:string,content?:string}> */
    public array $messagesLog = [];

    public function chat(array $messages, array $params = []): array
    {
        $this->messagesLog = $messages;
        return ['role' => 'assistant', 'content' => 'answer'];
    }
}

/**
 * 暴露 chunkText 与尺寸参数，便于测试重叠切片。
 */
class TestDocCommand extends \Mtphp\Console\Commands\AiDocCommand
{
    public function setSizes(int $max, int $overlap): void
    {
        $this->maxChunkLen  = $max;
        $this->chunkOverlap = $overlap;
    }

    public function chunkTextPublic(string $c): array
    {
        return $this->chunkText($c);
    }
}

class AiTestExtensions extends TestCase
{
    public function testEmbeddingsCacheHitsSkipApi(): void
    {
        $gw  = new ScriptedEmbedGateway('https://example.com/v1', 'k', 'm');
        $emb = new Embeddings($gw, 'emb-model', null, new TestArrayCache());

        $emb->embed(['alpha', 'beta']);
        Assert::assertSame(1, $gw->calls, '首次批量嵌入应调用 1 次 API');

        $emb->embed(['alpha', 'beta']);
        Assert::assertSame(1, $gw->calls, '相同文本二次嵌入应命中缓存，不再调用 API');

        $emb->embed(['alpha', 'gamma']);
        Assert::assertSame(2, $gw->calls, '混入未缓存文本应仅触发一次新 API 调用');
    }

    public function testEmbeddingsWithoutCacheAlwaysCalls(): void
    {
        $gw  = new ScriptedEmbedGateway('https://example.com/v1', 'k', 'm');
        $emb = new Embeddings($gw, 'emb-model');
        $emb->embed(['a', 'b']);
        $emb->embed(['a', 'b']);
        Assert::assertSame(2, $gw->calls, '无缓存时应每次都调用 API');
    }

    public function testChunkOverlapBetweenWindows(): void
    {
        $cmd = new TestDocCommand();
        $cmd->setSizes(100, 30);
        $content = "## 章节一\n" . str_repeat('内容行X。', 80); // 远超 100 字符，触发滑动窗口切分
        $chunks = $cmd->chunkTextPublic($content);
        Assert::assertTrue(count($chunks) >= 2, '超长段落应被切成多个窗口片段');

        $found = false;
        for ($k = 0; $k < count($chunks) - 1; $k++) {
            $tail = mb_substr($chunks[$k]['text'], -30);
            if (mb_strpos($chunks[$k + 1]['text'], $tail) === 0) {
                $found = true;
                break;
            }
        }
        Assert::assertTrue($found, '相邻窗口应保留尾部重叠内容');
    }

    public function testSemanticCacheReportsHit(): void
    {
        $gw  = new SemanticTestGateway('https://example.com/v1', 'k', 'm');
        $emb = new Embeddings($gw, 'm');

        $prompt = '如何定义路由？';
        $id     = md5($prompt);
        $store  = new ArrayVectorStore();
        $store->upsert($id, [1.0, 0.0, 0.0], ['prompt' => $prompt]);
        $cache = new TestArrayCache();
        $cache->set('ai:cache:' . $id, 'cached answer');

        $sc = new SemanticCache($gw, $emb, $store, $cache, ['enabled' => true, 'threshold' => 0.5]);
        $ans = $sc->ask([['role' => 'user', 'content' => $prompt]]);
        Assert::assertEquals('cached answer', $ans, '命中应返回缓存回答');
        Assert::assertTrue($sc->getLastHit() === true, '应标记为命中');
        Assert::assertTrue(($sc->getLastScore() ?? 0.0) > 0.9, '命中相似度应较高');

        // 未索引的提问 → 未命中，走真实 chat
        $sc2 = new SemanticCache($gw, $emb, new ArrayVectorStore(), $cache, ['enabled' => true, 'threshold' => 0.5]);
        $ans2 = $sc2->ask([['role' => 'user', 'content' => '一个全新的问题']]);
        Assert::assertEquals('fresh answer', $ans2);
        Assert::assertTrue($sc2->getLastHit() === false, '未索引应标记为未命中');
    }

    public function testAgentKeepsMultiTurnMemory(): void
    {
        $gw    = new RecordingGateway('https://example.com/v1', 'k', 'm');
        $agent = new Agent($gw, new ToolRegistry());

        $agent->run('第一轮问题');
        $afterFirst = $gw->messagesLog;
        Assert::assertTrue(isset($afterFirst[0]['role']) && $afterFirst[0]['role'] === 'system');

        $agent->run('第二轮问题');
        $afterSecond = $gw->messagesLog;
        $text = json_encode($afterSecond, JSON_UNESCAPED_UNICODE);
        Assert::assertTrue(mb_strpos($text, '第一轮问题') !== false, '第二轮应携带第一轮记忆');
        Assert::assertTrue(mb_strpos($text, '第二轮问题') !== false, '第二轮问题应出现在消息中');
        Assert::assertTrue($afterSecond[0]['role'] === 'system', 'system 提示词应始终位于首位');

        // 记忆可清空
        $agent->reset();
        Assert::assertSame([], $agent->history(), 'reset 后历史应为空');
    }

    public function testAgentCustomSystemPrompt(): void
    {
        $gw    = new RecordingGateway('https://example.com/v1', 'k', 'm');
        $agent = (new Agent($gw, new ToolRegistry()))->withSystemPrompt('你是运维助手');
        $agent->run('查一下状态');
        Assert::assertSame('你是运维助手', $gw->messagesLog[0]['content'] ?? null);
    }

    public function testFallbackGatewayFailover(): void
    {
        $down1 = new ThrowingGateway('https://a.example.com/v1', 'k', 'm');
        $down2 = new ThrowingGateway('https://b.example.com/v1', 'k', 'm');
        $ok    = new WorkingGateway('https://c.example.com/v1', 'k', 'm');

        // 第一个失败 → 自动切到第二个（成功）
        $fb = new FallbackGateway([$down1, $ok]);
        $msg = $fb->chat([['role' => 'user', 'content' => 'hi']]);
        Assert::assertEquals('ok', $msg['content'], '故障转移后应命中可用供应商');

        // 全部失败 → 抛出最后一个异常
        $fb2 = new FallbackGateway([$down1, $down2]);
        $thrown = null;
        try {
            $fb2->chat([['role' => 'user', 'content' => 'hi']]);
        } catch (AiException $e) {
            $thrown = $e;
        }
        Assert::assertNotNull($thrown, '全部失败应抛出最终异常');
        Assert::assertSame(503, $thrown->getStatus());

        // embed 同样故障转移
        $fb3 = new FallbackGateway([$down1, $ok]);
        Assert::assertEquals([[1.0]], $fb3->embed('hello'));
    }

    public function testVisionSendsMultimodalContent(): void
    {
        $gw  = new RecordingGateway('https://example.com/v1', 'k', 'm');
        $msg = $gw->vision('图里有什么？', ['data:image/png;base64,AAAA']);
        Assert::assertEquals('answer', $msg['content'] ?? null);

        $content = $gw->messagesLog[0]['content'] ?? null;
        Assert::assertTrue(is_array($content), '视觉消息 content 应为数组（多模态）');
        Assert::assertContains(json_encode($content, JSON_UNESCAPED_UNICODE), 'image_url', '应包含 image_url 内容块');
        $hasImage = false;
        foreach ($content as $block) {
            if (($block['type'] ?? '') === 'image_url' && ($block['image_url']['url'] ?? '') === 'data:image/png;base64,AAAA') {
                $hasImage = true;
            }
        }
        Assert::assertTrue($hasImage, '应原样透传 data URL 图片');
    }

    public function testVisionReadsLocalImageAsDataUrl(): void
    {
        // 1x1 透明 PNG
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $file = sys_get_temp_dir() . '/mtphp_vision_' . uniqid('', true) . '.png';
        file_put_contents($file, $png);

        $gw     = new RecordingGateway('https://example.com/v1', 'k', 'm');
        $gw->vision('描述这张图', [$file]);
        $content = $gw->messagesLog[0]['content'] ?? [];
        $dataUrl = '';
        foreach ($content as $block) {
            if (($block['type'] ?? '') === 'image_url') {
                $dataUrl = $block['image_url']['url'] ?? '';
            }
        }
        Assert::assertTrue(str_starts_with($dataUrl, 'data:image/png;base64,'), '本地图片应被 base64 为 data URL：' . $dataUrl);
        unlink($file);
    }

    public function testVisionThrowsOnMissingImage(): void
    {
        $gw     = new RecordingGateway('https://example.com/v1', 'k', 'm');
        $thrown = null;
        try {
            $gw->vision('描述', ['/no/such/file.png']);
        } catch (AiException $e) {
            $thrown = $e;
        }
        Assert::assertNotNull($thrown, '缺失图片应抛出 AiException');
    }

    public function testStructuredFallsBackToPlainChat(): void
    {
        // 第一次（JSON 模式）返回非 JSON；第二次（普通 chat 兜底）返回合法 JSON
        $gw = new ScriptedGateway([
            ['role' => 'assistant', 'content' => '抱歉，我无法按 JSON 输出'],
            ['role' => 'assistant', 'content' => '{"name":"张三","age":18}'],
        ]);
        $data = $gw->structured(
            [['role' => 'user', 'content' => '提取姓名年龄']],
            ['type' => 'object', 'properties' => ['name' => ['type' => 'string']]]
        );
        Assert::assertEquals(['name' => '张三', 'age' => 18], $data, '结构化兜底应解析普通 chat 返回的 JSON');
    }

    public function testStructuredExtractsJsonFromMarkdown(): void
    {
        // structured 会先尝试 JSON 模式（此处非合法 JSON → 兜底），再普通 chat 返回 Markdown 包裹的 JSON
        $md = "好的：\n```json\n{\"city\":\"武汉\"}\n```";
        $gw = new ScriptedGateway([
            ['role' => 'assistant', 'content' => $md],
            ['role' => 'assistant', 'content' => $md],
        ]);
        $data = $gw->structured(
            [['role' => 'user', 'content' => '城市？']],
            ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]]
        );
        Assert::assertEquals(['city' => '武汉'], $data, '应能从 Markdown 代码块中提取 JSON');
    }
}

/**
 * 始终抛错的网关（用于测试 FallbackGateway）。
 */
class ThrowingGateway extends Gateway
{
    public function chat(array $messages, array $params = []): array
    {
        throw new AiException('down', 503);
    }

    public function embed($input, ?string $model = null, ?int $batchSize = null)
    {
        throw new AiException('down', 503);
    }
}

/**
 * 始终成功的网关（用于测试 FallbackGateway）。
 */
class WorkingGateway extends Gateway
{
    public function chat(array $messages, array $params = []): array
    {
        return ['role' => 'assistant', 'content' => 'ok'];
    }

    public function embed($input, ?string $model = null, ?int $batchSize = null)
    {
        return [[1.0]];
    }
}
