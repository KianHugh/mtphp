<?php
declare(strict_types=1);

namespace Mtphp;

/**
 * 配置管理：加载 config/*.php，支持点号多级读取（app.name）
 */
class Config
{
    /** @var array<string,mixed> 配置树 */
    protected array $items = [];

    public function __construct(string $path)
    {
        if (is_dir($path)) {
            foreach (glob($path . '/*.php') ?: [] as $file) {
                $key            = basename($file, '.php');
                $this->items[$key] = require $file;
            }
        }
    }

    /**
     * 读取配置；支持 "app.timezone" 形式，缺省返回 $default
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $segments = explode('.', $key);
        $value    = $this->items;

        foreach ($segments as $seg) {
            if (!is_array($value) || !array_key_exists($seg, $value)) {
                return $default;
            }
            $value = $value[$seg];
        }
        return $value;
    }

    public function set(string $key, mixed $value): void
    {
        $segments = explode('.', $key);
        $arr      = &$this->items;
        foreach ($segments as $seg) {
            if (!isset($arr[$seg]) || !is_array($arr[$seg])) {
                $arr[$seg] = [];
            }
            $arr = &$arr[$seg];
        }
        $arr = $value;
    }

    public function all(): array
    {
        return $this->items;
    }

    /**
     * 保存当前配置树快照（用于应用级覆盖后复位，常驻内存模式下避免跨请求串配置）
     *
     * @return array<string,mixed>
     */
    public function snapshot(): array
    {
        return $this->items;
    }

    /**
     * 恢复配置树快照
     *
     * @param array<string,mixed> $snapshot
     */
    public function restore(array $snapshot): void
    {
        $this->items = $snapshot;
    }

    /**
     * 叠加一层应用级配置目录（app/<应用>/config/*.php），同名 key 覆盖全局值。
     *
     * 与全局配置按「配置文件名」为顶层键做浅覆盖：例如应用目录下的 app.php
     * 会整体替换全局 app.php；若需精细合并，可在应用配置里自行读取全局值。
     * 仅加载存在的文件，目录不存在时不做任何改动。
     */
    public function overlay(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*.php') ?: [] as $file) {
            $key = basename($file, '.php');
            $data = require $file;
            if (is_array($data)) {
                $this->items[$key] = array_key_exists($key, $this->items) && is_array($this->items[$key])
                    ? $this->deepMerge($this->items[$key], $data)
                    : $data;
            }
        }
    }

    /**
     * 递归合并两个配置数组，$override 的同名键覆盖 $base（数组键递归合并）
     */
    protected function deepMerge(array $base, array $override): array
    {
        foreach ($override as $k => $v) {
            if (is_array($v) && isset($base[$k]) && is_array($base[$k])) {
                $base[$k] = $this->deepMerge($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }
        return $base;
    }
}
