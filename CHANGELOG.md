# 更新日志 (Changelog)

本文件记录 MTPHP 的所有重要变更。格式遵循 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.1.0/)，
版本号遵循 [语义化版本 2.0.0](https://semver.org/lang/zh-CN/)。

## [1.2.1] - 2026-12-24

### 修复（PHP 8.0 兼容性）
- 修复 `Mtphp\Database\Query` 中 first-class callable `$this->quoteColumn(...)`（PHP 8.1 语法）导致 PHP 8.0 解析报错、数据库相关测试集体失败的问题，改用箭头函数。
- `helpers.php` 新增 `array_is_list()` polyfill 并移除 `abort()` 的 `never` 返回类型（均为 PHP 8.1 特性），保证 `Support\Xml` / `Support\Csv` 等在 8.0 下可用。
- `ValidationException` 移除无效的 `use RuntimeException` 并改用 `\RuntimeException`，消除 PHP 8.0 下的 use 告警。
- `tests/fixtures.php` 在 PHP 8.0 下依据 `getColumnMeta()` 还原数值列类型，对齐 8.1+ `pdo_sqlite` 原生类型返回行为。
- `tests/RequestValidateTest` 反射私有属性补充 `setAccessible(true)`（PHP 8.0 必需）；`tests/QueryFromSubTest` 删除无效的 `use PDO`。
- `AGENTS.md` 新增《版本管理与发布约定（项目记忆）》章节，固化版本递增规则、发版流程、PHP 8.0 兼容底线与凭据安全红线。
- 验证：PHP 8.0 / 8.1 / 8.2 / 8.3 / 8.4 五版本 CI 全绿，670 用例全通过。

## [1.2.0] - 2026-12-24

### 新增（多数据库驱动）
- 新增 `Mtphp\Database\Drivers\` 驱动抽象层（`DriverInterface` / `DriverFactory` + `MysqlDriver` / `PgsqlDriver` / `SqliteDriver` / `SqlsrvDriver`），按 `driver` 键自动适配 DSN、标识符引用、分页写法、UPSERT 方言与自增主键取法；未配置时默认回退 MySQL，保持向后兼容。SQL Server 依赖 `pdo_sqlsrv` 扩展。

### 新增（多结果集）
- 新增 `Mtphp\Database\MultiResultConnector` 可选契约，支持存储过程 / 批处理返回多个结果集（`[结果集1, 结果集2, ...]`）；未实现的连接器回退为「单结果集包一层」，不破坏既有第三方实现。

### 新增（约定式多应用路由）
- 新增 `Mtphp\Routing\ControllerResolver`：显式路由未命中时，按目录约定把 `/{应用}/{控制器路径}/{动作}` 映射到多应用 / 多级控制器，支持斜杠与点号两种层级分隔符，采用「存在性探测」兼容多种写法。
- 视图按当前应用隔离（`Template::setCurrentApp`），常驻内存模式下请求结束复位，避免跨请求串应用；在 `config/route.php` 通过 `multi_app` 配置启用。

### 新增（AI 协作文档）
- 新增 `AGENTS.md`：面向 AI 编程助手（Claude Code / Cursor / Codex 等）的**框架速览与应用开发指南**。涵盖两种项目形态（源码仓库 / Composer 依赖安装）的目录对照、请求生命周期、路由/控制器/视图/数据库/模型/中间件/鉴权/队列/迁移/计划任务/AI 能力的准确代码速查、编码规范、硬性约束（商标表述红线、零依赖、版权）、验证方式与常见坑。用户安装框架后把它放到项目根目录，AI 即可零上下文正确开发业务功能。
- 新增 `ai:init` 命令（`Mtphp\Console\Commands\AiInitCommand`）：一键把 `AGENTS.md` 与 `llms.txt` 从框架包复制到**用户项目根目录**（自动向上定位 composer.json 中 require 了 kianhugh/mtphp 的项目根，避免误写进 vendor 包内；已存在默认跳过，`--force` 覆盖，用于框架升级后同步最新文档）。
- `llms.txt` 项目导航新增 `AGENTS.md` 条目；`README.md` AI 章节补充 `ai:init` 用法说明。

## [1.1.0] - 2026-11-05

### 新增（AI 原生能力，零依赖）
- 新增 `Mtphp\Ai\` 组件全家桶：大模型网关 `Gateway`（兼容 OpenAI / DeepSeek / 通义等，支持 SSE 流式、JSON 结构化抽取、Embeddings 向量化）、向量检索 `VectorStore`（内存 / 文件 / Redis / MySQL 四种后端）、工具调用智能体 `Agent`、`Tool` / `ToolRegistry`、语义缓存 `SemanticCache`、`Embeddings`、`Similarity`（余弦相似度）、异常 `AiException`。
- 新增 `ai()` 全局助手与 `config/ai.php`：一行 `ai()->provider()->chat(...)` 即可调用；密钥与参数支持环境变量覆盖。
- 新增命令行：`ai:config`（快速配置密钥 / 模型 / 参数，写入 `.env`）、`ai:chat`（命令行对话，支持流式 / 多模态视觉）、`ai:doc`（基于《使用手册》的 RAG 问答 demo）、`ai:ping`（密钥与连通性自检）、`make:ai`（自然语言生成脚手架：controller / model / middleware / command / job / seed 六类）、`mcp`（启动 MCP 服务，对接 Claude Desktop / Cursor 等 AI 编程助手）。
- 新增零依赖单测 `tests/AiTest.php`：覆盖网关解析、SSE 解析、结构化抽取、向量检索、Agent 工具循环、Manager 默认值、Embeddings 批量拆分等。
- `README.md` 增加 AI 原生卖点；`使用手册.md` 新增第 29 章《AI 原生能力》。

### 修复
- `Gateway::embed()` 新增按供应商 `batch_size` 自动拆分批量向量化的能力，规避阿里百炼等接口「单次 batch 不得超过 10 条」的限制（`HTTP 400 InvalidParameter`）。`config/ai.php` 各供应商 `embeddings.batch_size` 现默认：openai=100、deepseek=50、moonshot=50、dashscope=10（可通过 `AI_<PROVIDER>_EMBED_BATCH` 环境变量覆盖）。

### 增强（AI 网关加固）
- `Gateway` 可靠性升级：① TLS 证书校验默认开启（`verify_ssl`，生产安全默认；自签/内网调试置 `false` 即可）；② 对 `429` 限流与 `5xx` 服务端错误按指数退避自动重试（默认最多 2 次），并优先尊重响应头 `Retry-After`；③ 回收每次 `chat`/`embed` 的 token 用量（`getLastUsage()`）；④ 支持注入 PSR-3 日志器或 `callable($level,$msg,$ctx)` 实现全链路可观测（`setLogger()`）。对应 `config/ai.php` 新增 `defaults.verify_ssl` / `defaults.max_retries` / `defaults.retry_base_delay_ms`（均有 `AI_*` 环境变量覆盖），并由 `ai()` 助手在应用/CLI 上下文自动接入框架日志器。
- `Embeddings` 接入可选缓存（框架 `CacheInterface`）：相同文本（同模型）直接命中缓存、跳过向量化 API，省 token / 降延迟；`Manager` 已默认接入框架缓存。
- `ai:doc` 文档 RAG 增强：① 切片改为「标题断点 + 滑动窗口」并保留相邻窗口重叠（`chunk_overlap`，默认 150 字符），避免语义在边界被截断；② 增量索引（`--index` 仅新增/变更片段进向量库，已索引片段自动跳过，全量重建仍可用 `--rebuild`）。对应 `config/ai.php` 新增 `rag.chunk_size` / `rag.chunk_overlap` / `rag.cache_ttl`。
- `SemanticCache` 增强：新增 `getLastHit()` / `getLastScore()` 暴露命中状态与相似度；`ai:chat` 接入语义缓存（`semantic_cache.enabled` 开启或 `--cache` 强制开启），命中时输出「[语义缓存命中]」、未命中输出「[语义缓存未命中] 已写入」，省 token 可见。
- `Agent` 增强：① 系统提示词可配置（构造 `options['system_prompt']` 或 `withSystemPrompt()`）；② 新增多轮记忆——`run()` 之间自动保留对话历史（连续对话上下文），支持 `remember()` 预载、`reset()` 清空、`options['memory_limit']` 限制历史条数防窗口溢出。
- 新增 `FallbackGateway`（多供应商故障转移）：把多个供应商网关（openai → deepseek → 通义…）封装为一个，暴露与 `Gateway` 完全一致的 `chat`/`embed`/`structured`/`stream`，可无缝替换用于 `Agent`/`SemanticCache`；任一供应商失败（含 429/5xx 重试后仍失败）自动切换到下一个，全部失败才抛出。`Manager::fallback(['openai','deepseek',...])` 便捷构造，对应 `config/ai.php` 新增 `failover`（可用 `AI_FAILOVER` 环境变量覆盖）。
- `Manager` 新增常用便捷方法：`summarize()`（摘要）/ `translate()`（翻译）/ `classify()`（文本分类，从给定标签选一）/ `extract()`（按 JSON Schema 结构化抽取），一行即可完成高频 AI 任务；并新增 `withProvider()` 注入自定义主网关（高级用法 / 测试）。
- `make:ai` 脚手架增强：① 支持类型扩展为 controller / model / middleware / command / job / seed 六类，每种类型都有针对性的系统提示词与落地目录（如 `app/Jobs`、`app/Seeders`、`app/Console/Commands`）；② 生成后自动用 `php -l` 做语法校验，且采用「先写临时文件、校验通过才落盘」策略——语法错误的代码只展示、绝不覆盖已有好文件；③ 生成模型（`--type=model`）时支持 `--migration` / `-m` 联动生成建表迁移（按类名推导表名）。
- 新增 `ai:ping` 命令：配置完密钥后一键自检——向供应商发起极简对话并输出连通状态、耗时、所用模型与 token 用量；`--embeddings` 可额外检测向量化接口连通性。`ai:chat` 新增 `--image`（逗号分隔多张图片，路径或 data URL）开启多模态视觉问答。
- `Gateway` 新增 `vision()` 多模态视觉对话（OpenAI 兼容 vision 协议：文本 + 图片 base64 自动编码）；`structured()` 结构化抽取增加兜底——当供应商不支持 / 拒绝 `response_format=json_object` 模式、或返回不可解析内容时，自动回退到「普通 chat 明确要求输出 JSON + 正则提取第一个 JSON 对象」，提升对更多供应商的兼容性。
- `mcp` 工具扩军：在原有 `mtphp_list_routes` / `mtphp_make_model` / `mtphp_run_migration` / `mtphp_explain_error` 基础上，新增 `mtphp_read_file`（读取项目内文件，带目录穿越防护与 1MB 上限）、`mtphp_run_sql`（只读 SQL 查询，仅放行 SELECT/SHOW/EXPLAIN/DESCRIBE/WITH/PRAGMA，自动限制返回行数，杜绝误删改）、`mtphp_ai_chat`（直接向已配置供应商发起对话，让 AI 编程助手借大模型能力回答 mtphp 相关问题）。

## [1.0.0] - 2026-10-27

首个开源正式版本。

### 新增
- 核心框架 `Mtphp\`：服务容器、服务提供者、配置管理、路由、请求/响应、中间件管道。
- 零依赖 ORM 与查询构造器（基于 PDO 多驱动，内置内存 SQLite 测试夹具，测试无需外部数据库）。
- 模板引擎（Blade 风格语法，思想借鉴、独立实现，不含任何第三方商标代码）。
- 队列、事件、缓存、验证、HTTP 客户端、会话、认证等常用组件。
- 命令行工具 `bin/mtphp`，支持 FPM 与 Swoole 常驻内存双运行模式。
- 零依赖测试基座 `tests/run.php`：自动发现并运行 `tests/*Test.php`，具有 CI 友好的退出码。
- 详尽中文文档：`README.md`、约 172KB 的 `使用手册.md`、`DESIGN.md`。
- 开源配套文件：`LICENSE`（MIT）、`CONTRIBUTING.md`、`SECURITY.md`、`COPYRIGHT`。

### 许可证
- 以 **MIT 许可证** 开源，版权归属 **武汉麦麦心选网络科技有限公司**。
