<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Console\Commands;

use Mtphp\Console\Command;

/**
 * ai:init —— 把「AI 协作指南」复制到项目根目录
 *
 * 随框架分发两份面向 AI 编程助手的文档：
 *   · AGENTS.md   —— 应用开发版（装好框架后在项目里开发业务时，AI 自动读取的说明书）
 *   · llms.txt    —— 精简索引（供 llms.txt 约定的爬虫/AI 工具发现）
 *
 * 运行 `php bin/mtphp ai:init` 后，这两份文件会落到项目根目录，
 * Claude Code / Cursor / Codex 等工具即可自动感知 mtphp 的用法与约束。
 *
 * 目标目录定位：
 *   · 源码仓库形态：项目根即框架根（bin/mtphp 的上一级）；
 *   · Composer 依赖安装形态：向上查找 composer.json 中 require 了 kianhugh/mtphp
 *     的那一层作为项目根，避免把文档写进 vendor 包内部。
 *
 * 示例：
 *   php bin/mtphp ai:init                # 复制（已存在则跳过）
 *   php bin/mtphp ai:init --force        # 覆盖已存在的文档
 */
class AiInitCommand extends Command
{
    /** 包名（用于在 composer.json 里识别真正的项目根） */
    private const PACKAGE = 'kianhugh/mtphp';

    /** 要分发的 AI 文档（框架根内的相对路径） */
    private const DOCS = ['AGENTS.md', 'llms.txt'];

    public function configure(): void
    {
        $this->name        = 'ai:init';
        $this->description = '把 AI 协作指南（AGENTS.md / llms.txt）复制到项目根目录';
    }

    public function handle(): int
    {
        $force = (bool) $this->option('force', false);
        $frameworkRoot = $this->frameworkRoot();
        $projectRoot   = $this->projectRoot();

        // 框架根判定失败时兜底：以命令所在包的根（Console/Commands 向上三级）
        if ($frameworkRoot === '') {
            $frameworkRoot = dirname(__DIR__, 3);
        }

        $copied = 0;
        foreach (self::DOCS as $rel) {
            $src = $frameworkRoot . '/' . $rel;
            if (!is_file($src)) {
                $this->warn('跳过（框架内不存在）：' . $rel);
                continue;
            }
            $dst = $projectRoot . '/' . $rel;
            if (is_file($dst) && !$force) {
                $this->line('已存在，跳过（--force 可覆盖）：' . $dst);
                continue;
            }
            if (@copy($src, $dst) === false) {
                $this->error('复制失败：' . $src . ' → ' . $dst);
                continue;
            }
            $copied++;
            $this->info('已写入：' . $dst);
        }

        if ($copied === 0 && !is_file($projectRoot . '/AGENTS.md')) {
            $this->error('没有成功写入任何文档，请检查目录权限。');
            return 1;
        }

        $this->line('');
        $this->info('完成。Claude Code / Cursor / Codex 等 AI 工具会自动读取项目根目录的 AGENTS.md。');
        $this->line('提示：框架升级后可再执行一次本命令（加 --force）同步最新文档。');
        return 0;
    }

    /**
     * 框架根（包根）：本命令文件位于 <包根>/mtphp/Console/Commands/，向上三级即包根。
     */
    private function frameworkRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * 项目根定位：
     *   1. 从包根向上最多 8 层，找到第一个「composer.json 的 require 里声明了 kianhugh/mtphp」的目录；
     *   2. 找不到（源码仓库/免安装形态）则项目根 = 包根（bin/mtphp 所在目录即根）。
     */
    private function projectRoot(): string
    {
        $dir = $this->frameworkRoot();
        for ($i = 0; $i < 8 && $dir !== '' && $dir !== dirname($dir); $i++) {
            $json = $dir . '/composer.json';
            if (is_file($json)) {
                $data = json_decode((string) file_get_contents($json), true);
                $require = (array) ($data['require'] ?? []);
                if (isset($require[self::PACKAGE])) {
                    return $dir;   // 这一层的项目把 mtphp 当依赖 → 它才是用户项目根
                }
            }
            $dir = dirname($dir);
        }
        // 兜底：源码仓库 / 免安装形态，直接用 getRoot()（bin/mtphp 的上一级）
        return $this->getRoot();
    }
}
