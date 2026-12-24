# mtphp — LLM / AI 协作指南

> 本文件**专为大型语言模型（LLM）与 AI 编程助手阅读而写**，帮助 AI 在改动本仓库时快速建立正确心智模型、少走弯路。
> 人工开发者请优先阅读 `README.md`（快速开始）与 `使用手册.md`（完整手册）；总体设计见 `DESIGN.md`。
>
> 版权所有 (c) 武汉麦麦心选网络科技有限公司。开源许可：MIT（声明见 `composer.json`）。

---

## 1. 这是什么

mtphp 是一款**零依赖、零配置即可用**的现代 PHP 框架，定位"使用简单、配置简单"。它把主流 PHP 框架常见的能力（RESTful 路由、查询构造器、模板引擎、中间件、ORM、队列、邮件、事件、迁移、计划任务、HTTP 客户端等）做了**独立实现**，并以中文注释 + 中文文档为主。

- 核心命名空间 `Mtphp\`（源码目录 `mtphp/`），应用命名空间 `App\`（源码目录 `app/`）。
- 同时支持 **FPM 模式**与 **Swoole 常驻内存模式**：同一套业务/核心代码，运行时若检测到 Swoole 扩展则启用连接池与协程，否则自动降级为单连接。Windows 仅 FPM 可跑，Swoole 需 Linux/WSL。
- 仅依赖 PHP 内置扩展（PDO 等），**无 Composer 运行时依赖**。

## 2. 目录结构（顶部）

```
mtphp/                      # 仓库根
├── README.md               # 快速开始
├── 使用手册.md             # 完整中文手册（文档站 http://mtphp.msiyu.com/docs 即由此切分）
├── DESIGN.md               # 总体设计方案
├── composer.json           # PSR-4: Mtphp\ → mtphp/ ; 含 helpers.php
├── .gitignore
│
├── mtphp/                  # 框架核心源码（命名空间 Mtphp\）
│   ├── App.php             # 应用引导 / 生命周期
│   ├── Container.php       # IoC 容器 + 依赖注入（反射结果按类缓存）
│   ├── Router.php / Route.php  # 路由收集 / 匹配 / 编译缓存；门面式注册
│   ├── Middleware.php      # 中间件管道（洋葱模型）
│   ├── Config.php          # 配置加载 / 多级合并 / 环境
│   ├── Facade.php          # 门面基类
│   ├── helpers.php         # 全局助手（response/view/config/app/logger/cache…）
│   ├── Http/               # Request / Response + 安全中间件（SecurityHeaders / Csrf）
│   ├── Database/           # Connection(PDO,读写分离) / Query / Transaction / Model / Pool / DB
│   ├── View/               # Template(编译缓存) / Compiler（{{ }}、@if、布局两遍渲染）
│   ├── Markdown/           # 零依赖 Markdown → HTML（文档站用）
│   ├── Cache/ Log/         # 极简文件缓存 / 文件日志（零配置可用）
│   ├── Auth/ Queue/ Mail/ Events/ Console/ Migration/ Scheduling/ …
│   └── Exception/          # 统一异常
│
├── app/                    # 业务应用（命名空间 App\）
│   ├── Controllers/ Models/ Middleware/ Views/ Routes/ Seeders/
│
├── config/                 # 配置文件（PHP 数组返回）：app / database / route / log / cache / 等
├── database/               # 迁移与种子（migrations / seeders）
├── public/                 # Web 根目录（唯一对外入口 index.php）
├── runtime/                # 运行时生成（路由缓存 / 模板编译 / 日志），可写、gitignore
├── tests/                  # 零依赖测试：*Test.php + run.php 运行器，无需 PHPUnit
└── bin/                    # mtphp(CLI 入口) / server.php(Swoole) / bench.php(压测)
```

## 3. 关键组件与典型用法

- **路由**：`app/Routes/routes.php` 中用 `Route::get/post/put/delete/group(...)`；支持 `{id:\d+}` 正则约束、前缀/中间件/命名空间分组；动作支持 `Controller@method`、`[Ctrl::class,'method']`、闭包。命中后编译缓存到 `runtime/cache/routes.php` 做 O(1) 查表。
- **控制器**：`App\Controllers\*` 下普通类，方法接收 `Mtphp\Http\Request` 与路由参数；返回 `Template::render('view',$data)` 或 `response()->json(...)`。
- **数据库**：`use Mtphp\Database\DB;` 后 `DB::table('t')->where(...)->orderBy(...)->limit(...)->select()`；事务 `DB::transaction(fn()=>…)`，支持嵌套 savepoint；模型 `Mtphp\Database\Model` 提供静态 `find/where/create/update/delete` + `query()` 桥接（ORM-lite，表名按类名推导，零配置可用）。
- **视图模板**：自研轻量引擎，编译期转纯 PHP 缓存到 `runtime/views`；`{{ }}` 自动转义、`{!! !!}` 不转义；`@if/@foreach/@include`；布局用 `@extends/@section/@yield/@parent`（两遍渲染）。**表述为"Blade 风格 · 思想借鉴 · 独立实现"，不叫 Blade。**
- **中间件**：签名 `function($request,$next)`，洋葱模型；框架内置 `SecurityHeaders`、`Csrf`（默认开启，可在 `config/app.php` 的 `security` 段关闭或 `csrf_except` 放行）。
- **其它组件**（测试已覆盖，按需使用）：Auth（多 guard + remember）、Queue（数据库队列）、Mail、Events（订阅/增强）、Crypt、Migration（`bin/mtphp migrate/rollback`）、Scheduling（计划任务 `schedule:run`/`schedule:work`）、HTTP Client（并发/重试）、Image（压缩）、Collection、Cache Lock、CORS、API Resource、Markdown、DocCache。

## 4. 编码与命名规范

- 命名空间严格 PSR-4：`Mtphp\`（核心）、`App\`（应用）。
- 类 `PascalCase`，方法/属性 `camelCase`，常量 `UPPER_SNAKE`。
- 公共 API 必须有 PHPDoc；关键性能点注明原因。
- 热路径避免 `__call`/`__get` 魔法，用直接方法调用。
- 异常优先：错误抛异常，由统一处理器转友好响应。
- 注释用中文，力求详尽（项目传统）。

## 5. 测试与验证

- 运行：`php tests/run.php`（框架自带零依赖运行器，自动发现并执行 `tests/*Test.php`）。无需 PHPUnit。
- 改动核心/业务后**务必**跑全量测试确认全绿，再交付。
- 压测：`php bin/bench.php`（零依赖 curl_multi 并发）；生产级用 wrk/ab + Swoole 常驻。

## 6. 给 AI 的硬性约束（务必遵守）

1. **商标红线**：模板引擎只说"Blade 风格 · 思想借鉴 · 独立实现"；**绝不**命名为 Blade、绝不宣称兼容/仿制 Laravel / ThinkPHP；命名空间固定 `Mtphp\`，代码与文档不得出现 `Illuminate/Symfony/Think`。
2. **零依赖**：不要引入新的第三方 Composer 运行时依赖（这是框架定位）。
3. **版权与许可**：不要改动文件版权头与 `composer.json` 的 license 字段，除非用户明确要求。
4. **不要提交敏感内容**：`.ssh/`（含隧道私钥）、`runtime/`、`public/runtime/`、`config/` 中的真实密码/token 都不应进入版本库（已在 `.gitignore`）。
5. **环境路径**：文档/示例中避免硬编码绝对路径（如 `D:\www\mtphp`），用相对或通用表述。

## 7. 常见改动清单（AI 操作指引）

- 新增页面：写路由（`app/Routes/routes.php`）+ 控制器（`app/Controllers`）+ 视图（`app/Views`）。
- 新增数据表：`database/migrations/` 加迁移类 → `php bin/mtphp migrate`。
- 新增 CLI 命令：在 CLI 命令注册处增加子命令（参考 `bin/mtphp` 顶部用法）。
- 新增计划任务：在调度定义处注册（cron 表达式）→ `php bin/mtphp schedule:run`。
- 任何改动后：`php tests/run.php` 验证。

---

*本文件是给 AI 的"项目说明书"，不替代人工文档。如与 `DESIGN.md`/`使用手册.md` 冲突，以人工文档与代码为准。*
