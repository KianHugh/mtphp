---
name: mtphp-dev
description: 在 mtphp 零依赖 PHP 框架（Mtphp\ 核心 + App\ 应用，FPM/Swoole 双模式）中进行开发、修 Bug、加功能或排查问题时使用。适用场景：新增路由/控制器/视图、改数据库查询或模型、调中间件/认证/队列/邮件/事件/迁移/计划任务、定位请求生命周期问题、运行 tests/run.php 验证改动。且需遵守"Blade 风格·思想借鉴·独立实现"的商标红线与零依赖约束时使用。
---

# mtphp 开发技能

帮助 AI 在 **mtphp** 框架仓库内安全、合规地开发与改动。mtphp 是一款零依赖、零配置即可用的现代 PHP 框架，核心命名空间 `Mtphp\`（目录 `mtphp/`），应用命名空间 `App\`（目录 `app/`），同时支持 FPM 与 Swoole 常驻内存双模式，仅依赖 PHP 内置扩展。

## 何时使用

- 在 `mtphp/` 核心或 `app/` 应用中新增/修改代码。
- 排查请求生命周期、路由匹配、数据库、模板渲染、中间件等问题。
- 新增页面、CLI 命令、计划任务、数据迁移。
- 任何改动后需要验证（跑测试）。

## 核心约束（务必先读 LLMS.md 与 DESIGN.md）

1. **商标红线**：模板引擎只称"Blade 风格 · 思想借鉴 · 独立实现"。**绝不**命名为 Blade，绝不宣称兼容/仿制 Laravel 或 ThinkPHP；命名空间固定 `Mtphp\`，不得出现 `Illuminate/Symfony/Think`。
2. **零依赖**：不要引入新的第三方 Composer 运行时依赖。
3. **版权/许可**：不要改动文件版权头与 `composer.json` 的 license 字段，除非用户明确要求。
4. **安全**：不要把 `.ssh/`（隧道私钥）、`runtime/`、`public/runtime/`、`config/` 中的真实密钥提交进版本库。
5. **路径**：避免硬编码绝对路径（如 `D:\www\mtphp`），用相对/通用表述。

## 工作流程

1. **建立心智模型**：先读 `LLMS.md`（AI 指南）与 `DESIGN.md`（设计）；需要接口细节再读对应核心类（`mtphp/` 下）。
2. **定位改动点**：
   - 路由：`app/Routes/routes.php`
   - 控制器：`app/Controllers/*`
   - 模型/数据：`mtphp/Database/`（DB/Query/Model）与 `app/Models/*`
   - 视图：`app/Views/*`（指令 `{{ }}``{!! !!}`、`@if/@foreach/@include`、`@extends/@section/@yield/@parent`）
   - 中间件：`mtphp/Http/Middleware/` 与 `app/Middleware/*`
   - CLI：`bin/mtphp` 顶部用法 + 命令注册处
   - 迁移：`database/migrations/` → `php bin/mtphp migrate`
   - 计划任务：调度定义处（cron 表达式）→ `php bin/mtphp schedule:run`
3. **遵循规范**：PSR-4（`Mtphp\`/`App\`）、类 PascalCase、方法 camelCase、公共 API 加 PHPDoc、中文注释、热路径避免 `__call`/`__get` 魔法。
4. **验证**：运行 `php tests/run.php` 确认全绿后再交付；如改动性能相关，可用 `php bin/bench.php` 压测。

## 验证

- 唯一测试入口：`php tests/run.php`（零依赖运行器，自动发现 `tests/*Test.php`）。
- 任何核心/业务改动后必须跑它；全绿才算通过。

## 提示

- FPM 与 Swoole 共用业务代码；Windows 仅 FPM 可跑，Swoole 需 Linux/WSL。
- 路由有编译缓存（`runtime/cache/routes.php`），开发期会每次重建；若改路由不生效，清缓存。
- 模板有编译缓存（`runtime/views/`），改模板不生效时清缓存。
