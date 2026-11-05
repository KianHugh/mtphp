<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

use Mtphp\Http\Client;

/**
 * AI 网关（零依赖，兼容 OpenAI Chat / Embeddings 接口）
 *
 * 聊天、流式、结构化抽取、向量化统一入口；底层复用框架自带的
 * Mtphp\Http\Client（curl），无需引入 Guzzle。通过构造时注入 Client 并
 * setTransport() 即可在离线环境下单元测试。
 *
 * 用法：
 *   $gw = new Gateway('https://api.openai.com/v1', $apiKey, 'gpt-4o-mini');
 *   $msg = $gw->chat([['role'=>'user','content'=>'你好']]);
 *   $gw->stream([...], fn($t) => print($t));          // SSE 流式
 *   $vec = $gw->embed('一段文本');                       // 向量
 *   $gw->vision('图里是什么？', ['/path/a.jpg']);        // 多模态视觉
 */
class Gateway
{
    protected string $baseUrl;
    protected string $apiKey;
    protected string $model;
    /** @var array<string,mixed> */
    protected array $params;
    protected Client $client;
    /** @var array<string,mixed> 可靠性与传输选项：verify_ssl / max_retries / retry_base_delay_ms */
    protected array $options;
    /** @var callable|object|null 可注入日志器（PSR-3 对象或 callable($level,$msg,$ctx)），用于可观测 */
    protected $logger = null;
    /** @var array<string,mixed>|null 最近一次请求回收的 token 用量（chat / embed） */
    protected ?array $lastUsage = null;

    /**
     * @param array<string,mixed> $params  默认参数：temperature / top_p / max_tokens / timeout
     * @param array<string,mixed> $options 可靠性选项：
     *        verify_ssl          bool   是否校验 TLS 证书（默认 true，生产应开启）
     *        max_retries         int    对 429/5xx 的最大重试次数（默认 2，即最多 3 次）
     *        retry_base_delay_ms int    指数退避基数（默认 500ms：500→1000→2000…）
     */
    public function __construct(
        string $baseUrl,
        string $apiKey,
        string $model,
        array $params = [],
        ?Client $client = null,
        array $options = []
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey  = $apiKey;
        $this->model   = $model;
        $this->params  = array_merge([
            'temperature' => 0.7,
            'top_p'       => 1.0,
            'max_tokens'  => 2048,
            'timeout'     => 30,
        ], $params);
        $this->options = array_merge([
            'verify_ssl'          => true,
            'max_retries'         => 2,
            'retry_base_delay_ms' => 500,
        ], $options);
        $this->client  = $client ?? new Client();
    }

    /**
     * 注入日志器（可观测）：接受 PSR-3 风格对象（含 info/warning/error…方法），
     * 或 callable(string $level, string $message, array $context = [])。传 null 关闭日志。
     *
     * @param callable|object|null $logger
     */
    public function setLogger($logger): self
    {
        $this->logger = $logger;
        return $this;
    }

    /**
     * 覆盖单项可靠性选项（链式）。
     */
    public function setOption(string $key, $value): self
    {
        $this->options[$key] = $value;
        return $this;
    }

    /**
     * 取最近一次 chat / embed 请求回收的 token 用量（如 ['prompt_tokens'=>..,'completion_tokens'=>..,'total_tokens'=>..]）。
     * 未调用或接口未返回时为 null。
     *
     * @return array<string,mixed>|null
     */
    public function getLastUsage(): ?array
    {
        return $this->lastUsage;
    }

    /**
     * 内部日志：日志器为空时静默；PSR-3 对象按级别调用同名方法，callable 接收级别参数。
     *
     * @param array<string,mixed> $context
     */
    protected function log(string $level, string $message, array $context = []): void
    {
        $l = $this->logger;
        if ($l === null) {
            return;
        }
        if (is_callable($l)) {
            ($l)($level, $message, $context);
            return;
        }
        if (is_object($l) && method_exists($l, $level)) {
            $l->$level($message, $context);
        }
    }

    public function withModel(string $model): self
    {
        $this->model = $model;
        return $this;
    }

    /**
     * 合并默认参数（返回新实例，便于链式局部覆盖）
     *
     * @param array<string,mixed> $params
     */
    public function withParams(array $params): self
    {
        $this->params = array_merge($this->params, $params);
        return $this;
    }

    /**
     * 发起一次聊天补全，返回助手消息数组（含 role / content / tool_calls）。
     *
     * @param list<array{role:string,content?:string,tool_calls?:array,tool_call_id?:string}> $messages
     * @param array<string,mixed> $params 覆盖：model / temperature / top_p / max_tokens / tools / tool_choice / response_format ...
     * @return array{role:string,content:string,tool_calls?:array}
     * @throws AiException
     */
    public function chat(array $messages, array $params = []): array
    {
        $p = array_merge($this->params, $params);
        $body = [
            'model'       => $params['model'] ?? $this->model,
            'messages'    => $messages,
            'temperature' => $p['temperature'] ?? 0.7,
            'top_p'       => $p['top_p'] ?? 1.0,
            'max_tokens'  => $p['max_tokens'] ?? 2048,
            'stream'      => false,
        ];
        foreach (['tools', 'tool_choice', 'response_format', 'stop'] as $k) {
            if (array_key_exists($k, $params)) {
                $body[$k] = $params[$k];
            }
        }

        $raw  = $this->request('POST', '/chat/completions', $body, (int) ($p['timeout'] ?? 30));
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['choices'][0]['message'])) {
            throw new AiException('无效的聊天响应：' . $raw, 0, $raw);
        }
        // 回收 token 用量（便于计量 / 成本观测）
        $this->lastUsage = isset($data['usage']) && is_array($data['usage']) ? $data['usage'] : null;
        return $data['choices'][0]['message'];
    }

    /**
     * 结构化抽取：给定 JSON Schema，要求模型只输出符合该结构的 JSON 对象。
     *
     * @param list<array{role:string,content?:string}> $messages
     * @param array<string,mixed> $schema JSON Schema（type=object, properties, required）
     * @return array<string,mixed> 解析后的关联数组
     * @throws AiException
     */
    public function structured(array $messages, array $schema, array $params = []): array
    {
        $schemaJson = json_encode($schema, JSON_UNESCAPED_UNICODE);
        $sys = [
            'role'    => 'system',
            'content' => "你只输出一个 JSON 对象，且必须严格符合以下 JSON Schema，不要任何解释或 Markdown 代码块：\n" . $schemaJson,
        ];
        $msgs = array_merge([$sys], $messages);

        // 优先使用原生 JSON 模式（response_format=json_object）
        try {
            $msg = $this->chat($msgs, array_merge($params, [
                'response_format' => ['type' => 'json_object'],
            ]));
            $decoded = json_decode($msg['content'] ?? '', true);
            if (is_array($decoded)) {
                return $decoded;
            }
            // 返回了内容但不是合法 JSON：落到下面的“普通 chat + 提取”兜底
            $this->log('warning', 'structured：JSON 模式返回不可解析内容，回退普通 chat 提取');
        } catch (AiException $e) {
            // 部分供应商不支持 response_format / 抛错：回退普通 chat
            $this->log('warning', 'structured：JSON 模式失败，回退普通 chat 提取', ['error' => $e->getMessage()]);
        }

        // 兜底：普通 chat 明确要求只输出 JSON，再从回复中提取第一个 JSON 对象
        $fallbackSys = [
            'role'    => 'system',
            'content' => "请只返回一个 JSON 对象（不要任何解释、不要 Markdown 代码块、不要外围多余字符），"
                . "必须严格符合以下 JSON Schema：\n" . $schemaJson,
        ];
        $msg = $this->chat(array_merge([$fallbackSys], $messages), $params);
        $decoded = $this->extractJson($msg['content'] ?? '');
        if (!is_array($decoded)) {
            throw new AiException('结构化输出兜底提取失败：' . ($msg['content'] ?? ''), 0, $msg['content'] ?? '');
        }
        return $decoded;
    }

    /**
     * 从文本中提取第一个 JSON 对象（容错：兼容 ```json 包裹与前后多余字符）。
     *
     * @return array<string,mixed>|null
     */
    protected function extractJson(string $text): ?array
    {
        $text = trim($text);
        // 去掉可能的 Markdown 代码块包裹
        if (preg_match('/```(?:json)?\s*(.*?)\s*```/s', $text, $m)) {
            $text = $m[1];
        }
        $start = strpos($text, '{');
        $end   = $start === false ? false : strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }
        $json = substr($text, $start, $end - $start + 1);
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * 多模态视觉对话：把文本与若干图片一起发给模型（OpenAI 兼容 vision 协议）。
     *
     * 图片可为本地文件路径（自动 base64 并探测 MIME）或已是 data URL
     * （形如 data:image/png;base64,xxxx）。返回助手消息数组。
     *
     * @param list<string> $images 图片路径或 data URL
     * @return array{role:string,content:string}
     * @throws AiException
     */
    public function vision(string $prompt, array $images, array $params = []): array
    {
        $content = [['type' => 'text', 'text' => $prompt]];
        foreach ($images as $img) {
            $content[] = ['type' => 'image_url', 'image_url' => ['url' => $this->toImageUrl($img)]];
        }
        return $this->chat([['role' => 'user', 'content' => $content]], $params);
    }

    /**
     * 把图片路径 / data URL 统一为 OpenAI 兼容 vision 协议所需的 data URL。
     *
     * @throws AiException
     */
    protected function toImageUrl(string $img): string
    {
        if (preg_match('#^data:[^;]+;base64,#i', $img)) {
            return $img; // 已是 data URL，原样返回
        }
        if (!is_file($img)) {
            throw new AiException('图片文件不存在：' . $img, 0);
        }
        $mime = (function_exists('mime_content_type') ? @mime_content_type($img) : false) ?: 'application/octet-stream';
        $b64  = base64_encode((string) file_get_contents($img));
        return 'data:' . $mime . ';base64,' . $b64;
    }

    /**
     * 向量化（Embeddings 接口）。
     *
     * 当 $batchSize 给定且批量条数超过该值时，自动按 $batchSize 拆分为多个
     * 请求（部分供应商如阿里百炼限制单次 batch ≤ 10），结果按输入顺序合并。
     *
     * @param string|list<string> $input 单条文本或批量
     * @param string|null $model 覆盖嵌入模型
     * @param int|null $batchSize 单次批量上限（>0 时生效）；为 null 则不分批
     * @return array<int,float>|list<array<int,float>> 单条返回向量数组；批量返回向量数组的数组
     * @throws AiException
     */
    public function embed($input, ?string $model = null, ?int $batchSize = null)
    {
        $isBatch = is_array($input);
        $items   = $isBatch ? $input : [$input];

        // 按供应商批量上限拆分，避免超出接口单次 batch 限制（如 dashscope ≤10）
        if ($batchSize !== null && $batchSize > 0 && count($items) > $batchSize) {
            $vectors = [];
            foreach (array_chunk($items, $batchSize) as $piece) {
                foreach ($this->embed($piece, $model, null) as $vec) {
                    $vectors[] = $vec;
                }
            }
            return $vectors;
        }

        $body = [
            'model' => $model ?? $this->model,
            'input' => $items,
        ];
        $raw  = $this->request('POST', '/embeddings', $body, (int) ($this->params['timeout'] ?? 30));
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['data']) || !is_array($data['data'])) {
            throw new AiException('无效的向量化响应：' . $raw, 0, $raw);
        }
        // 回收 token 用量
        $this->lastUsage = isset($data['usage']) && is_array($data['usage']) ? $data['usage'] : null;
        $vectors = [];
        foreach ($data['data'] as $item) {
            $vectors[] = $item['embedding'] ?? [];
        }
        return $isBatch ? $vectors : ($vectors[0] ?? []);
    }

    /**
     * 流式聊天（SSE），逐块回调 $onToken，返回完整内容文本。
     *
     * @param list<array{role:string,content?:string}> $messages
     * @param callable(string):void $onToken 每收到一段增量文本时回调
     * @param array<string,mixed> $params
     * @throws AiException
     */
    public function stream(array $messages, callable $onToken, array $params = []): string
    {
        $p = array_merge($this->params, $params);
        $body = [
            'model'       => $params['model'] ?? $this->model,
            'messages'    => $messages,
            'temperature' => $p['temperature'] ?? 0.7,
            'top_p'       => $p['top_p'] ?? 1.0,
            'max_tokens'  => $p['max_tokens'] ?? 2048,
            'stream'      => true,
        ];

        $full   = '';
        $buffer = '';
        $verifySsl = (bool) ($this->options['verify_ssl'] ?? true);
        $ch = curl_init($this->baseUrl . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->apiKey,
                'Accept: text/event-stream',
            ],
            CURLOPT_POSTFIELDS     => json_encode($body),
            CURLOPT_TIMEOUT        => (int) ($p['timeout'] ?? 30),
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
            CURLOPT_WRITEFUNCTION  => function ($ch, string $chunk) use ($onToken, &$buffer, &$full): int {
                $this->refFeedSse($buffer, $full, $chunk, $onToken);
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        if ($ok === false) {
            throw new AiException('流式请求失败：' . curl_error($ch), 0, '');
        }
        curl_close($ch);
        // 处理缓冲里残留的（未以换行结尾的）最后一段
        $this->refFeedSse($buffer, $full, '', $onToken, true);
        return $full;
    }

    /**
     * SSE 增量解析（可独立测试）：追加 chunk 到 buffer，按行解析 data: 事件，
     * 提取 choices[0].delta.content 交给 $onToken。done=true 时强制处理残余。
     *
     * 用静态引用式的辅助方法（避免 stream 闭包里调用实例方法时的绑定问题）。
     *
     * @param callable(string):void $onToken
     */
    protected function refFeedSse(string &$buffer, string &$full, string $chunk, callable $onToken, bool $done = false): void
    {
        $buffer .= $chunk;
        while (($pos = strpos($buffer, "\n")) !== false) {
            $line = substr($buffer, 0, $pos);
            $buffer = substr($buffer, $pos + 1);
            $this->handleSseLine($line, $onToken, $full);
        }
        if ($done && $buffer !== '') {
            $this->handleSseLine($buffer, $onToken, $full);
            $buffer = '';
        }
    }

    protected function handleSseLine(string $line, callable $onToken, string &$full): void
    {
        $line = trim($line);
        if ($line === '' || !str_starts_with($line, 'data:')) {
            return;
        }
        $payload = trim(substr($line, 5));
        if ($payload === '[DONE]') {
            return;
        }
        $data = json_decode($payload, true);
        if (!is_array($data)) {
            return;
        }
        $delta = $data['choices'][0]['delta']['content'] ?? '';
        if (is_string($delta) && $delta !== '') {
            $full .= $delta;
            $onToken($delta);
        }
    }

    /**
     * 发送一次非流式请求，返回原始响应体（已校验 HTTP 状态）。
     *
     * 内置可靠性策略：
     *   - TLS 校验默认开启（verify_ssl=false 仅用于自签/内网调试）；
     *   - 对 429（限流）与 5xx（服务端错误）按指数退避自动重试，并优先尊重 Retry-After；
     *   - 每次请求与重试都通过注入的日志器输出可观测信息。
     *
     * @param array<string,mixed> $body
     * @throws AiException
     */
    protected function request(string $method, string $path, array $body, int $timeout): string
    {
        $verifySsl  = (bool) ($this->options['verify_ssl'] ?? true);
        $maxRetries = max(0, (int) ($this->options['max_retries'] ?? 2));
        $baseDelay  = max(0, (int) ($this->options['retry_base_delay_ms'] ?? 500));
        $retryable  = [429, 500, 502, 503, 504];

        $lastStatus = 0;
        $lastBody   = '';
        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            $client = $this->client
                ->baseUrl($this->baseUrl)
                ->withToken($this->apiKey)
                ->asJson()
                ->timeout($timeout)
                ->withOptions([
                    CURLOPT_SSL_VERIFYPEER => $verifySsl,
                    CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
                ]);
            $resp = $client->send($method, $path, $body);
            $lastStatus = $resp->status();
            $lastBody   = $resp->body();
            if ($resp->ok()) {
                $this->log('debug', 'AI 请求成功', ['path' => $path, 'status' => $lastStatus]);
                return $lastBody;
            }
            // 可重试（限流 / 服务端错误）且仍有次数：退避后继续
            if (in_array($lastStatus, $retryable, true) && $attempt < $maxRetries) {
                $delay = $this->nextRetryDelay($attempt, $baseDelay, $resp->header('Retry-After'));
                $this->log('warning', 'AI 请求可重试，准备退避', [
                    'path'    => $path,
                    'status'  => $lastStatus,
                    'attempt' => $attempt + 1,
                    'delay'   => $delay,
                ]);
                if ($delay > 0) {
                    usleep($delay * 1000);
                }
                continue;
            }
            break;
        }

        $this->log('error', 'AI 请求失败', ['path' => $path, 'status' => $lastStatus]);
        throw new AiException(
            'AI 接口返回 HTTP ' . $lastStatus . '：' . $lastBody,
            $lastStatus,
            $lastBody
        );
    }

    /**
     * 计算下一次重试退避毫秒：优先采用服务端 Retry-After（秒），否则按 2^attempt 指数增长，封顶 30s。
     */
    protected function nextRetryDelay(int $attempt, int $baseDelay, ?string $retryAfter): int
    {
        if ($retryAfter !== null && $retryAfter !== '') {
            $secs = (int) $retryAfter;
            if ($secs > 0 && (string) $secs === trim($retryAfter)) {
                return min($secs * 1000, 30000);
            }
        }
        return min((int) ($baseDelay * (2 ** $attempt)), 30000);
    }
}
