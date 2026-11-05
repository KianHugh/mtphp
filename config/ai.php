<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

/**
 * AI 配置（mtphp 内置 AI 能力 Mtphp\Ai\*）
 *
 * 通过 config('ai.*') 读取。所有密钥与可调参数均支持环境变量覆盖
 * （如 AI_OPENAI_API_KEY），便于生产与本地分离、密钥不入版本库。
 *
 * 快速配置（写入 .env，零改动本文件即可生效）：
 *   php bin/mtphp ai:config --provider=openai --key=sk-xxx --model=gpt-4o-mini
 *   php bin/mtphp ai:config --temperature=0.3 --max-tokens=4096
 *
 * 手动编辑本文件也可，但更推荐 ai:config —— 它会把敏感密钥写进 .env。
 */

$env = static function (string $key, $default) {
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : $v;
};

return [
    // 默认供应商（指向 providers 下的某个键）
    'default' => $env('AI_DEFAULT_PROVIDER', 'openai'),

    // 全局默认参数（单次调用可临时覆盖）
    'defaults' => [
        'temperature' => (float) $env('AI_DEFAULT_TEMPERATURE', 0.7),
        'top_p'       => (float) $env('AI_DEFAULT_TOP_P', 1.0),
        'max_tokens'  => (int)   $env('AI_DEFAULT_MAX_TOKENS', 2048),
        'timeout'     => (int)   $env('AI_DEFAULT_TIMEOUT', 30),
        'stream'      => false,
        // 可靠性与传输（AI 网关加固）
        'verify_ssl'          => in_array(strtolower((string) $env('AI_VERIFY_SSL', 'true')), ['1', 'true', 'on', 'yes'], true),
        'max_retries'         => (int)   $env('AI_MAX_RETRIES', 2),         // 对 429/5xx 的最大重试次数（默认 2，即最多 3 次）
        'retry_base_delay_ms' => (int)   $env('AI_RETRY_BASE_DELAY_MS', 500), // 指数退避基数：500→1000→2000…
    ],

    // 供应商（均兼容 OpenAI 的 /chat/completions 与 /embeddings 接口）
    'providers' => [
        'openai' => [
            'label'      => 'OpenAI',
            'base_url'   => $env('AI_OPENAI_BASE_URL', 'https://api.openai.com/v1'),
            'api_key'    => $env('AI_OPENAI_API_KEY', ''),
            'chat'       => ['model' => $env('AI_OPENAI_MODEL', 'gpt-4o-mini')],
            'embeddings' => [
                'model'      => $env('AI_OPENAI_EMBED_MODEL', 'text-embedding-3-small'),
                'dimensions' => (int) $env('AI_OPENAI_EMBED_DIM', 1536),
                'batch_size' => (int) $env('AI_OPENAI_EMBED_BATCH', 100),
            ],
        ],
        'deepseek' => [
            'label'      => 'DeepSeek',
            'base_url'   => $env('AI_DEEPSEEK_BASE_URL', 'https://api.deepseek.com/v1'),
            'api_key'    => $env('AI_DEEPSEEK_API_KEY', ''),
            'chat'       => ['model' => $env('AI_DEEPSEEK_MODEL', 'deepseek-chat')],
            'embeddings' => [
                'model'      => $env('AI_DEEPSEEK_EMBED_MODEL', ''),
                'dimensions' => (int) $env('AI_DEEPSEEK_EMBED_DIM', 0),
                'batch_size' => (int) $env('AI_DEEPSEEK_EMBED_BATCH', 50),
            ],
        ],
        'moonshot' => [
            'label'      => 'Moonshot / Kimi',
            'base_url'   => $env('AI_MOONSHOT_BASE_URL', 'https://api.moonshot.cn/v1'),
            'api_key'    => $env('AI_MOONSHOT_API_KEY', ''),
            'chat'       => ['model' => $env('AI_MOONSHOT_MODEL', 'moonshot-v1-8k')],
            'embeddings' => [
                'model'      => $env('AI_MOONSHOT_EMBED_MODEL', ''),
                'dimensions' => (int) $env('AI_MOONSHOT_EMBED_DIM', 0),
                'batch_size' => (int) $env('AI_MOONSHOT_EMBED_BATCH', 50),
            ],
        ],
        'dashscope' => [
            'label'      => '阿里云百炼 / 通义千问',
            'base_url'   => $env('AI_DASHSCOPE_BASE_URL', 'https://dashscope.aliyuncs.com/compatible-mode/v1'),
            'api_key'    => $env('AI_DASHSCOPE_API_KEY', ''),
            'chat'       => ['model' => $env('AI_DASHSCOPE_MODEL', 'qwen-plus')],
            'embeddings' => [
                'model'      => $env('AI_DASHSCOPE_EMBED_MODEL', 'text-embedding-v3'),
                'dimensions' => (int) $env('AI_DASHSCOPE_EMBED_DIM', 1024),
                'batch_size' => (int) $env('AI_DASHSCOPE_EMBED_BATCH', 10),
            ],
        ],
    ],

    // 向量存储（RAG 检索 / 语义缓存用）
    'vector_store' => [
        'driver' => $env('AI_VECTOR_DRIVER', 'file'), // array | file | redis | mysql
        'path'   => $env('AI_VECTOR_PATH', 'runtime/ai_vectors.json'), // file 驱动
        'table'  => $env('AI_VECTOR_TABLE', 'ai_vectors'),             // mysql 驱动
    ],

    // RAG 文档索引（ai:doc 切分与缓存参数）
    'rag' => [
        'chunk_size'    => (int) $env('AI_RAG_CHUNK_SIZE', 900),     // 单片段最大字符数
        'chunk_overlap' => (int) $env('AI_RAG_CHUNK_OVERLAP', 150),  // 相邻片段重叠字符数（避免边界丢上下文）
        'cache_ttl'     => (int) $env('AI_RAG_CACHE_TTL', 86400),    // 向量缓存过期秒数
    ],

    // 多供应商故障转移（FallbackGateway）：按顺序尝试，前一个失败自动切换下一个。
    // 留空则默认仅用 default 供应商。可用 AI_FAILOVER=openai,deepseek,dashscope 覆盖。
    'failover' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) $env('AI_FAILOVER', ''))
    ))),

    // 语义缓存（可选；命中相似历史提问直接复用回答，省 token）
    'semantic_cache' => [
        'enabled'   => (bool) $env('AI_SEMANTIC_CACHE', false),
        'threshold' => (float) $env('AI_SEMANTIC_THRESHOLD', 0.92),
        'ttl'      => (int)   $env('AI_SEMANTIC_TTL', 86400),
    ],
];
