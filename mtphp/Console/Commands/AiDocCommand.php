<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Console\Commands;

use Mtphp\Ai\AiException;
use Mtphp\Ai\FileVectorStore;
use Mtphp\Console\Command;

/**
 * ai:doc —— 基于框架文档的 RAG 问答（文档助手）
 *
 * 把《使用手册》等 Markdown 切分成片段、向量化入库，再按语义检索 + 大模型作答。
 * 这是 Mtphp\Ai 整条链路（Embeddings → VectorStore → 检索 → 聊天）的端到端演示。
 *
 * 示例：
 *   php bin/mtphp ai:doc --index                 # 构建/重建文档索引
 *   php bin/mtphp ai:doc --ask="如何定义路由？"   # 提问（无索引会自动构建）
 *   php bin/mtphp ai:doc --ask="模型怎么用" --top-k=3
 */
class AiDocCommand extends Command
{
    protected string $storePath = 'runtime/ai_doc_vectors.json';
    protected int $maxChunkLen = 900;
    protected int $chunkOverlap = 150;

    public function configure(): void
    {
        $this->name        = 'ai:doc';
        $this->description = '基于框架文档的 RAG 问答（文档助手 demo）';
    }

    public function handle(): int
    {
        $root = $this->getRoot();
        $rag = (array) (ai()->config()['rag'] ?? []);
        $this->maxChunkLen  = (int) ($rag['chunk_size'] ?? 900);
        $this->chunkOverlap = (int) ($rag['chunk_overlap'] ?? 150);
        $source = (string) $this->option('source', '');
        if ($source === '') {
            foreach (['使用手册.md', 'docs/manual.md', 'README.md'] as $cand) {
                if (is_file($root . '/' . $cand)) {
                    $source = $root . '/' . $cand;
                    break;
                }
            }
        }
        if ($source === '' || !is_file($source)) {
            $this->error('未找到文档源文件，请用 --source=路径 指定（如 使用手册.md）。');
            return 1;
        }

        $providerName = (string) $this->option('provider', ai()->config()['default'] ?? 'openai');
        $store = new FileVectorStore($root . '/' . $this->storePath);

        if ((bool) $this->option('rebuild', false)) {
            $store->flush();
        }

        $ask = (string) $this->option('ask', '');

        if ($ask !== '' && $store->count() === 0) {
            $this->info('索引为空，正在自动构建…');
            $this->buildIndex($source, $store, $providerName);
        } elseif ((bool) $this->option('index', false)) {
            $this->buildIndex($source, $store, $providerName);
        }

        if ($ask !== '') {
            $this->answer($ask, $store, $providerName);
        } else {
            $this->info('索引已完成。可用 `php bin/mtphp ai:doc --ask="你的问题"` 提问。');
        }
        return 0;
    }

    /**
     * 切分文档 → 向量化 → 入库（支持增量：已索引片段跳过，仅索引新增/变更片段）
     */
    protected function buildIndex(string $source, FileVectorStore $store, string $providerName): void
    {
        $chunks = $this->chunkFile($source);
        if ($chunks === []) {
            $this->warn('文档未切分出任何片段。');
            return;
        }
        $rebuild = (bool) $this->option('rebuild', false);
        $this->info('切分出 ' . count($chunks) . ' 个片段（overlap=' . $this->chunkOverlap . '），开始向量化…');

        try {
            $emb = ai()->embeddings($providerName);
        } catch (AiException $e) {
            $this->error('向量化初始化失败：' . $e->getMessage());
            $this->warn('请先用 `ai:config --provider=' . $providerName . ' --key=你的密钥` 配置密钥（该供应商需支持 embeddings）。');
            return;
        }

        // 增量：复用 Embeddings 缓存 + 跳过已在向量库的片段
        $toEmbed = [];   // 原始下标 => 片段
        $skipped = 0;
        foreach ($chunks as $i => $c) {
            $id = md5($c['title'] . '::' . $c['text']);
            if (!$rebuild && $store->has($id)) {
                $skipped++;
                continue;
            }
            $toEmbed[$i] = $c;
        }

        if ($toEmbed === []) {
            $this->info('无需更新：' . $skipped . ' 个片段均已索引（如需全量重建加 --rebuild）。');
            return;
        }

        $texts = array_map(static fn (array $c): string => $c['text'], $toEmbed);
        try {
            $vectors = $emb->embed($texts);
        } catch (AiException $e) {
            $this->error('向量化失败：' . $e->getMessage());
            return;
        }

        $j = 0;
        foreach ($toEmbed as $i => $c) {
            $vec = $vectors[$j] ?? [];
            $j++;
            if ($vec === []) {
                continue;
            }
            $store->upsert(md5($c['title'] . '::' . $c['text']), $vec, [
                'title' => $c['title'],
                'text'  => $c['text'],
            ]);
        }
        $store->persist();
        $this->info('索引完成：新增/更新 ' . count($toEmbed) . ' 个片段（跳过已索引 ' . $skipped
            . ' 个），写入 ' . $this->storePath);
    }

    /**
     * 语义检索 + 大模型作答
     */
    protected function answer(string $question, FileVectorStore $store, string $providerName): void
    {
        $hits = [];
        try {
            $emb   = ai()->embeddings($providerName);
            $qvec  = $emb->embed($question);
            $topK  = (int) $this->option('top-k', 5);
            $thr   = (float) $this->option('threshold', 0.0);
            $hits  = $store->search($qvec, $topK, $thr);
        } catch (AiException $e) {
            $this->error('检索/向量化失败：' . $e->getMessage());
            return;
        }

        if ($hits === []) {
            $this->warn('没有检索到相关片段，无法作答。');
            return;
        }

        $context = '';
        foreach ($hits as $h) {
            $context .= "【" . ($h['metadata']['title'] ?? '') . "】\n" . ($h['metadata']['text'] ?? '') . "\n\n";
        }

        $messages = [
            ['role' => 'system', 'content' => "你是 mtphp 框架的中文文档助手。只依据下面的文档片段回答，不要编造；"
                . "若片段中没有答案，请明确说明“文档未覆盖该问题”。用中文简洁作答。\n\n文档片段：\n" . $context],
            ['role' => 'user', 'content' => $question],
        ];

        try {
            $gw  = ai()->provider($providerName);
            $msg = $gw->chat($messages);
            $this->line('');
            $this->line('答：');
            $this->line($msg['content'] ?? '(空响应)');
            $this->line('');
            $this->line('参考片段：');
            foreach ($hits as $h) {
                $this->line(sprintf('  · %s（相似度 %.3f）', $h['metadata']['title'] ?? '', $h['score']));
            }
        } catch (AiException $e) {
            $this->error('作答失败（HTTP ' . $e->getStatus() . '）：' . $e->getMessage());
        }
    }

    /**
     * 读取文档并切分（透传 chunkText）。
     *
     * @return list<array{title:string,text:string}>
     */
    protected function chunkFile(string $source): array
    {
        $raw = file_get_contents($source);
        if ($raw === false) {
            return [];
        }
        return $this->chunkText($raw);
    }

    /**
     * 把 Markdown 切分为片段，支持两种机制：
     *  1）以标题（# ~ ######）作为天然断点，每个标题及其下属内容归为一个片段起点；
     *  2）超长片段按“滑动窗口”再切，相邻窗口之间保留 chunk_overlap 个字符的重叠，
     *     避免语义在切割边界处被截断丢失上下文。
     *
     * @return list<array{title:string,text:string}>
     */
    protected function chunkText(string $content): array
    {
        $maxLen  = $this->maxChunkLen;
        $overlap = $this->chunkOverlap;

        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        // 预处理为块：标题块（heading=true）或段落块（heading=false）
        $blocks  = [];
        $title   = '前言';
        $para    = [];
        $flushPara = static function () use (&$para, &$blocks, &$title): void {
            if ($para === []) {
                return;
            }
            $blocks[] = ['heading' => false, 'title' => $title, 'text' => implode("\n", $para)];
            $para = [];
        };
        foreach ($lines as $line) {
            if (preg_match('/^#{1,6}\s+(.*)$/u', $line, $m)) {
                $flushPara();
                $title = trim($m[1]);
                $blocks[] = ['heading' => true, 'title' => $title, 'text' => $line];
            } elseif (trim($line) === '') {
                $flushPara(); // 空行分隔段落
            } else {
                $para[] = $line;
            }
        }
        $flushPara();

        // 滑动窗口拼接：标题强制断点；超出 maxLen 时切新窗，并保留上一窗尾部重叠
        $chunks    = [];
        $curBlocks = [];
        $curLen    = 0;
        $lastText  = '';
        $pushChunk = static function () use (&$chunks, &$curBlocks, &$curLen, &$lastText, $overlap): void {
            if ($curBlocks === []) {
                return;
            }
            $text = implode("\n", array_map(static fn (array $b): string => $b['text'], $curBlocks));
            if ($overlap > 0 && $lastText !== '') {
                $tail   = mb_substr($lastText, max(0, mb_strlen($lastText) - $overlap));
                $text   = $tail . "\n" . $text;
            }
            $chunks[] = ['title' => $curBlocks[0]['title'], 'text' => $text];
            $lastText = $text;
            $curBlocks = [];
            $curLen = 0;
        };

        foreach ($blocks as $b) {
            if ($b['heading']) {
                $pushChunk();            // 标题作为新片段起点
                $curBlocks[] = $b;
                $curLen += mb_strlen($b['text']);
                continue;
            }
            $addLen = mb_strlen($b['text']);
            if ($curLen > 0 && $curLen + $addLen > $maxLen) {
                $pushChunk();
            }
            $curBlocks[] = $b;
            $curLen += $addLen;
        }
        $pushChunk();
        return $chunks;
    }
}
