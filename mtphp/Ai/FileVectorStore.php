<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

/**
 * 文件向量存储（零依赖，JSON 落盘）
 *
 * 把向量与元数据序列化到单个 JSON 文件，进程重启后仍在。适合文档级 RAG，
 * 无需 Redis / MySQL 即可工作。读写使用文件锁避免并发损坏。
 */
class FileVectorStore extends AbstractFlatVectorStore
{
    protected string $path;

    public function __construct(string $path)
    {
        $this->path = $path;
        $this->load();
    }

    public function load(): void
    {
        if (!is_file($this->path)) {
            $this->items = [];
            return;
        }
        $raw = file_get_contents($this->path);
        if ($raw === false || $raw === '') {
            $this->items = [];
            return;
        }
        $data = json_decode($raw, true);
        $this->items = is_array($data) ? $data : [];
    }

    public function persist(): void
    {
        $dir = dirname($this->path);
        if ($dir !== '' && !is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $tmp = $this->path . '.tmp';
        $ok  = file_put_contents($tmp, json_encode($this->export(), JSON_UNESCAPED_UNICODE), LOCK_EX);
        if ($ok !== false) {
            rename($tmp, $this->path);
        }
    }
}
