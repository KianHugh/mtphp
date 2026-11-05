<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

use Mtphp\Cache\CacheInterface;

/**
 * AI 组件管理器（工厂 + 默认配置）
 *
 * 从 config('ai') 解析出供应商、默认参数、向量存储与语义缓存，统一产出
 * Gateway / Embeddings / VectorStore / Agent / SemanticCache。无需逐个 new，
 * 也不用关心底层是 OpenAI 还是 DeepSeek——切换只在配置里改一个名字。
 *
 * 用法：
 *   $gw = ai()->provider();                 // 默认供应商
 *   $gw = ai()->provider('deepseek');       // 指定供应商
 *   $agent = ai()->agent($registry);        // 组装智能体
 *   $cache = ai()->semanticCache();         // 语义缓存（需开启）
 */
class Manager
{
    /** @var array<string,mixed> */
    protected array $config;
    protected string $root;
    /** @var callable|object|null 可注入日志器，透传给各 Gateway 用于可观测 */
    protected $logger = null;
    /** @var Gateway|null 注入的自定义主网关（高级用法 / 测试）；一旦设置，provider() 始终返回它 */
    protected ?Gateway $providerOverride = null;

    /**
     * @param array<string,mixed> $config 通常来自 config('ai')；缺失时退回内置默认值
     */
    public function __construct(array $config = [], string $root = '')
    {
        $this->config = array_merge(self::defaults(), $config);
        $this->root   = $root !== '' ? rtrim($root, '/\\') : getcwd();
    }

    /**
     * 内置默认配置（与 config/ai.php 同构；仅在配置文件缺失时兜底）
     *
     * @return array<string,mixed>
     */
    public static function defaults(): array
    {
        return [
            'default' => 'openai',
            'defaults' => [
                'temperature' => 0.7,
                'top_p'       => 1.0,
                'max_tokens'  => 2048,
                'timeout'     => 30,
                'stream'      => false,
                'verify_ssl'          => true,
                'max_retries'         => 2,
                'retry_base_delay_ms' => 500,
            ],
            'providers' => [
                'openai' => [
                    'label'      => 'OpenAI',
                    'base_url'   => 'https://api.openai.com/v1',
                    'api_key'    => '',
                    'chat'       => ['model' => 'gpt-4o-mini'],
                    'embeddings' => ['model' => 'text-embedding-3-small', 'dimensions' => 1536, 'batch_size' => 100],
                ],
                'deepseek' => [
                    'label'      => 'DeepSeek',
                    'base_url'   => 'https://api.deepseek.com/v1',
                    'api_key'    => '',
                    'chat'       => ['model' => 'deepseek-chat'],
                    'embeddings' => ['model' => '', 'dimensions' => 0, 'batch_size' => 50],
                ],
                'moonshot' => [
                    'label'      => 'Moonshot / Kimi',
                    'base_url'   => 'https://api.moonshot.cn/v1',
                    'api_key'    => '',
                    'chat'       => ['model' => 'moonshot-v1-8k'],
                    'embeddings' => ['model' => '', 'dimensions' => 0, 'batch_size' => 50],
                ],
                'dashscope' => [
                    'label'      => '阿里云百炼 / 通义千问',
                    'base_url'   => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
                    'api_key'    => '',
                    'chat'       => ['model' => 'qwen-plus'],
                    'embeddings' => ['model' => 'text-embedding-v3', 'dimensions' => 1024, 'batch_size' => 10],
                ],
            ],
            'vector_store' => [
                'driver' => 'file',
                'path'   => 'runtime/ai_vectors.json',
                'table'  => 'ai_vectors',
            ],
            'rag' => [
                'chunk_size'    => 900,
                'chunk_overlap' => 150,
                'cache_ttl'     => 86400,
            ],
            'failover' => [],
            'semantic_cache' => [
                'enabled'   => false,
                'threshold' => 0.92,
                'ttl'      => 86400,
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function config(): array
    {
        return $this->config;
    }

    /**
     * 注入日志器：透传给后续构造的 Gateway（PSR-3 对象或 callable($level,$msg,$ctx)）。
     *
     * @param callable|object|null $logger
     */
    public function setLogger($logger): self
    {
        $this->logger = $logger;
        return $this;
    }

    /**
     * 从默认配置抽取网关可靠性选项（TLS / 重试退避）。
     *
     * @return array<string,mixed>
     */
    protected function reliabilityOptions(): array
    {
        $d = $this->config['defaults'] ?? [];
        return [
            'verify_ssl'          => (bool) ($d['verify_ssl'] ?? true),
            'max_retries'         => (int) ($d['max_retries'] ?? 2),
            'retry_base_delay_ms' => (int) ($d['retry_base_delay_ms'] ?? 500),
        ];
    }

    /**
     * 构造一个聊天/工具调用网关。
     *
     * @throws AiException
     */
    public function provider(?string $name = null): Gateway
    {
        if ($this->providerOverride !== null) {
            return $this->providerOverride->setLogger($this->logger);
        }
        $name = $name ?? ($this->config['default'] ?? 'openai');
        $p    = $this->config['providers'][$name] ?? null;
        if (!is_array($p)) {
            throw new AiException('未配置的 AI 供应商：' . $name);
        }
        $gw = new Gateway(
            (string) ($p['base_url'] ?? ''),
            (string) ($p['api_key'] ?? ''),
            (string) ($p['chat']['model'] ?? ''),
            $this->config['defaults'] ?? [],
            null,
            $this->reliabilityOptions()
        );
        return $gw->setLogger($this->logger);
    }

    /**
     * 构造向量化封装（自动选用该供应商的 embeddings 模型）。
     *
     * @throws AiException
     */
    public function embeddings(?string $name = null): Embeddings
    {
        $name  = $name ?? ($this->config['default'] ?? 'openai');
        $p     = $this->config['providers'][$name] ?? null;
        if (!is_array($p)) {
            throw new AiException('未配置的 AI 供应商：' . $name);
        }
        $embModel  = (string) ($p['embeddings']['model'] ?? '');
        $model     = $embModel !== '' ? $embModel : (string) ($p['chat']['model'] ?? '');
        $batchSize = isset($p['embeddings']['batch_size']) ? (int) $p['embeddings']['batch_size'] : null;
        $gw        = new Gateway(
            (string) ($p['base_url'] ?? ''),
            (string) ($p['api_key'] ?? ''),
            $model,
            $this->config['defaults'] ?? [],
            null,
            $this->reliabilityOptions()
        );
        $gw->setLogger($this->logger);
        $cache    = $this->resolveCache();
        $cacheTtl = isset($this->config['rag']['cache_ttl']) ? (int) $this->config['rag']['cache_ttl'] : null;
        return new Embeddings($gw, $embModel !== '' ? $embModel : null, $batchSize, $cache, $cacheTtl);
    }

    /**
     * 构造多供应商故障转移网关（按 $names 顺序尝试，前一个失败自动切换下一个）。
     * 不传 $names 时回退到 config('ai.failover')，再回退到仅 default 供应商。
     *
     * @param list<string>|null $names
     * @throws AiException
     */
    public function fallback(?array $names = null): FallbackGateway
    {
        $names = $names ?? (array) ($this->config['failover'] ?? []);
        if ($names === []) {
            $names = [(string) ($this->config['default'] ?? 'openai')];
        }
        $gws = [];
        foreach ($names as $n) {
            $p = $this->config['providers'][$n] ?? null;
            if (!is_array($p)) {
                continue;
            }
            $gws[] = new Gateway(
                (string) ($p['base_url'] ?? ''),
                (string) ($p['api_key'] ?? ''),
                (string) ($p['chat']['model'] ?? ''),
                $this->config['defaults'] ?? [],
                null,
                $this->reliabilityOptions()
            );
        }
        if ($gws === []) {
            throw new AiException('FallbackGateway：未找到任何可用供应商');
        }
        $fb = new FallbackGateway($gws);
        $fb->setLogger($this->logger);
        return $fb;
    }

    /**
     * 注入自定义主网关（高级用法 / 测试）：一旦设置，provider() 将始终返回它
     * （Agent / SemanticCache / 便捷方法等会统一使用此网关）。传 null 取消注入。
     */
    public function withProvider(?Gateway $gw): self
    {
        $this->providerOverride = $gw;
        return $this;
    }

    /**
     * 文本摘要：用默认供应商对文本做简洁概括。
     *
     * @param int|null $maxTokens 摘要最大长度（字符，约等于 token）
     */
    public function summarize(string $text, ?string $name = null, ?int $maxTokens = null): string
    {
        $gw  = $this->provider($name);
        $sys = '请用简洁的中文概括下面文本的要点，控制在 ' . ($maxTokens ?? 200) . ' 字以内，只输出摘要本身。';
        $msg = $gw->chat([
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => $text],
        ]);
        return trim((string) ($msg['content'] ?? ''));
    }

    /**
     * 翻译：把文本翻译成目标语言（默认 English）。
     */
    public function translate(string $text, string $target = 'English', ?string $name = null): string
    {
        $gw  = $this->provider($name);
        $sys = '把下面的文本翻译成 ' . $target . '，只输出译文，不要任何解释或 Markdown。';
        $msg = $gw->chat([
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => $text],
        ]);
        return trim((string) ($msg['content'] ?? ''));
    }

    /**
     * 文本分类：从给定标签集合中选出最匹配的一个（容错：优先返回与标签前缀一致的结果）。
     *
     * @param list<string> $labels
     */
    public function classify(string $text, array $labels, ?string $name = null): string
    {
        $gw         = $this->provider($name);
        $labelsJson = json_encode(array_values($labels), JSON_UNESCAPED_UNICODE);
        $sys        = '把下面的文本归类到给定标签之一：' . $labelsJson
            . '。只输出最匹配的那个标签原文，不要任何解释。';
        $msg = $gw->chat([
            ['role' => 'system', 'content' => $sys],
            ['role' => 'user', 'content' => $text],
        ]);
        $out = trim((string) ($msg['content'] ?? ''));
        foreach ($labels as $label) {
            $label = (string) $label;
            if ($out === $label || str_starts_with($out, $label)) {
                return $label;
            }
        }
        return $out;
    }

    /**
     * 结构化抽取：按 JSON Schema 从文本中抽取结构化数据。
     *
     * @return array<string,mixed>
     */
    public function extract(string $text, array $schema, ?string $name = null): array
    {
        $gw = $this->provider($name);
        return $gw->structured([['role' => 'user', 'content' => $text]], $schema);
    }

    /**
     * 构造向量存储（按 config('ai.vector_store.driver') 选择后端）。
     */
    public function vectorStore(): VectorStoreInterface
    {
        $vs  = $this->config['vector_store'] ?? [];
        $drv = (string) ($vs['driver'] ?? 'array');
        switch ($drv) {
            case 'file':
                return new FileVectorStore($this->resolvePath((string) ($vs['path'] ?? 'runtime/ai_vectors.json')));
            case 'redis':
                $cache = $this->resolveCache();
                if ($cache !== null) {
                    return new RedisVectorStore($cache);
                }
                return new FileVectorStore($this->resolvePath('runtime/ai_vectors.json'));
            case 'mysql':
                try {
                    return new MysqlVectorStore((string) ($vs['table'] ?? 'ai_vectors'));
                } catch (\Throwable $e) {
                    return new ArrayVectorStore();
                }
            default:
                return new ArrayVectorStore();
        }
    }

    /**
     * 组装智能体。
     */
    public function agent(ToolRegistry $tools, ?string $name = null): Agent
    {
        return new Agent($this->provider($name), $tools);
    }

    /**
     * 多模态视觉对话（OpenAI 兼容 vision 协议）：把文本与图片一起发给模型。
     *
     * @param list<string> $images 图片路径或 data URL
     * @return array<string,mixed>
     */
    public function vision(string $prompt, array $images, ?string $name = null, array $params = []): array
    {
        return $this->provider($name)->vision($prompt, $images, $params);
    }

    /**
     * 构造语义缓存（需开启 semantic_cache.enabled）。
     */
    public function semanticCache(?string $name = null): SemanticCache
    {
        $opts  = $this->config['semantic_cache'] ?? [];
        $cache = $this->resolveCache();
        if ($cache === null) {
            // 退化：无缓存驱动时用文件缓存兜底（仍可用，只是写入磁盘）
            $cache = new \Mtphp\Cache\FileCache();
        }
        return new SemanticCache(
            $this->provider($name),
            $this->embeddings($name),
            $this->vectorStore(),
            $cache,
            $opts
        );
    }

    protected function resolvePath(string $path): string
    {
        if (preg_match('#^(/|[A-Za-z]:[\\/])#', $path)) {
            return $path; // 绝对路径
        }
        return $this->root . '/' . ltrim($path, '/\\');
    }

    protected function resolveCache(): ?CacheInterface
    {
        if (class_exists(\Mtphp\Cache\CacheManager::class)) {
            try {
                /** @var CacheInterface $c */
                $c = \Mtphp\Cache\CacheManager::resolve();
                return $c;
            } catch (\Throwable $e) {
                return null;
            }
        }
        return null;
    }
}
