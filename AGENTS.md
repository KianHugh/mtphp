# AGENTS.md — mtphp 框架 AI 协作指南（应用开发版）

> **阅读对象：AI 编程助手（Claude Code / Cursor / Codex / Copilot 等自动读取本文件的 Agent）**。
> 用户把 mtphp 装进项目后，把本文件放到**项目根目录**（运行 `php bin/mtphp ai:init` 可自动完成），
> AI 即可在不读任何其他文档的情况下正确地在这个项目里开发业务功能。
>
> 版权所有 (c) 武汉麦麦心选网络科技有限公司。开源许可：MIT（见 `composer.json`）。

---

## 1. 一句话心智模型

mtphp 是一款**零依赖、零配置即可用**的 PHP 8 框架：核心命名空间 `Mtphp\`（源码目录 `mtphp/`），应用命名空间 `App\`（源码目录 `app/`）。路由 / 查询构造器 / 模型 / 模板 / 中间件 / 队列 / 事件 / 迁移 / 计划任务 / 鉴权 / 校验 / AI 等主流能力全部为**框架自带独立实现**，不依赖任何第三方 Composer 包。同一套业务代码同时支持 **FPM** 与 **Swoole 常驻内存**双模式（检测到 swoole 扩展自动启用连接池/协程，否则自动降级）。

## 2. 两种项目形态（先判断你身处哪一种）

| | 源码仓库形态 | Composer 依赖安装形态 |
| --- | --- | --- |
| 框架核心 `Mtphp\` | 项目根 `mtphp/` | `vendor/kianhugh/mtphp/mtphp/` |
| 业务代码 `App\` | 项目根 `app/` | 项目根 `app/`（自己写） |
| 配置 | 项目根 `config/` | 项目根 `config/`（参考框架包内同名文件） |
| CLI 入口 | `bin/mtphp` | `vendor/bin/mtphp` |
| 文档 | 根目录 `使用手册.md` 等 | `vendor/kianhugh/mtphp/使用手册.md` |

两种形态下**业务代码写法完全一致**；区别只在框架核心与 CLI 的物理位置。
不要修改 `vendor/` 下任何文件；需要改框架行为时用继承/组合/事件，而不是直接改包。

## 3. 目录与请求生命周期

```
<项目根>/
├── app/                    # 你的业务代码（命名空间 App\）
│   ├── Controllers/        # 控制器
│   ├── Models/             # 模型（ORM-lite）
│   ├── Middleware/         # 业务中间件
│   ├── Views/              # 模板（.tpl）
│   ├── Routes/routes.php   # 路由注册（唯一入口）
│   └── Seeders/            # 数据填充
├── config/                 # PHP 数组配置：app / database / route / log / cache / ai / …
├── database/migrations/    # 迁移类
├── public/index.php        # 唯一对外入口
├── runtime/                # 运行时生成：路由缓存 runtime/cache/、模板编译 runtime/views/、日志（可写、不入库）
└── bin/ 或 vendor/bin/     # mtphp CLI
```

请求生命周期：`public/index.php` → `new Mtphp\App($root)` 引导（加载 `.env` + `config/`）→
全局中间件 → 路由匹配（编译缓存 O(1)）→ 路由/分组中间件 → 控制器动作 → 返回 `Response`。

## 4. 高频任务速查（代码均为可直接使用的准确写法）

### 4.1 新增一个页面（路由 + 控制器 + 视图）

`app/Routes/routes.php`：

```php
use Mtphp\Route;
use App\Controllers\UserController;

Route::get('/user/{id:\d+}', [UserController::class, 'show']);   // {id:\d+} 正则约束
Route::post('/user', [UserController::class, 'store']);
Route::group(['prefix' => '/admin', 'middleware' => [AuthMiddleware::class]], function () {
    Route::get('/dashboard', 'Admin\Controllers\DashboardController@index'); // Controller@method 也支持
});
Route::resource('/posts', PostController::class);                // RESTful 七动作一键注册
```

`app/Controllers/UserController.php`：

```php
namespace App\Controllers;

use Mtphp\Http\Request;

class UserController
{
    public function show(Request $request, string $id)   // 路由参数按序注入
    {
        return view('user/show', ['user' => \App\Models\User::find($id)]);
    }
    public function store(Request $request)
    {
        $data = validate($request->all(), ['name' => 'required|max:50', 'email' => 'required|email']);
        $user = \App\Models\User::create($data);
        return response()->json(['id' => $user->id], 201);
    }
}
```

`app/Views/user/show.tpl`：

```html
@extends('layouts.app')
@section('content')
  <h1>{{ $user['name'] }}</h1>   {{-- {{ }} 自动 HTML 转义；{!! !!} 不转义 --}}
@endsection
```

### 4.2 数据库（查询构造器 / 事务 / 模型）

```php
use Mtphp\Database\DB;
use Mtphp\Database\Model;

DB::table('users')->where('age', '>', 18)->orderBy('id', 'desc')->limit(10)->select();
DB::table('users')->whereNull('deleted_at')->count();
DB::table('users')->upsert([...], ['email'], ['name']);       // MySQL ON DUPLICATE KEY UPDATE
DB::transaction(function () { /* 嵌套自动 SAVEPOINT */ }, 2);  // 第二参数 = 重试次数

// ORM-lite：类名按蛇形推导表名（User → users），零配置可用
class User extends Model {
    protected ?bool $softDeletes = true;         // 软删除
    protected array $casts = ['score' => 'int'];
    public function posts() { return $this->hasMany(Post::class); }
}
User::find(1); User::where('age', '>', 18)->get();
User::with('posts')->get();                      // 关联预加载
User::withCount('posts')->get();                 // 关联计数
User::whereHas('posts', fn($q) => $q->where('status', 1))->get();
User::firstOrCreate(['email' => $e], ['name' => $n]);
```

### 4.3 视图指令速查（Blade 风格 · 思想借鉴 · 独立实现）

| 指令 | 说明 |
| --- | --- |
| `{{ $var }}` | 自动转义输出（支持 `{{ $a ?? '默认' }}` 等表达式） |
| `{!! $html !!}` | 原样输出（谨慎） |
| `@if/@elseif/@else/@endif`、`@foreach/@endforeach`、`@for`、`@while` | 流程控制 |
| `@include('partials.x', ['k' => 'v'])` | 子视图 |
| `@extends('layouts.app')` + `@section('x')…@endsection` + `@yield('x')` | 布局两遍渲染 |
| `@section('x')…@parent…@endsection` | 追加区块 |
| `@php … @endphp`、`{{-- 注释 --}}` | 原生 PHP / 模板注释（不输出） |

### 4.4 中间件 / 会话 / 鉴权 / 校验

```php
// 签名固定：function(Request $request, callable $next)
class AuthMiddleware {
    public function handle($request, $next) {
        if (!auth()->check()) return redirect('/login');
        return $next($request);
    }
}

session()->get('k'); session()->put('k', $v); session()->flash('msg', '成功');
auth()->attempt(['email' => $e, 'password' => $p]);   // 多 guard，见 config/auth.php
auth()->user(); auth()->loginUsingId(1);
$data = validate($_POST, ['title' => 'required|string|max:100']);  // 失败抛 ValidationException
jwt()->issue(['uid' => 1]);                            // config/jwt.php
```

### 4.5 缓存 / 队列 / 事件 / 邮件 / HTTP 客户端

```php
cache()->set('k', $v, 300);  cache()->get('k');
queue()->push(new SendMailJob($data));           // 文件驱动；php bin/mtphp queue:work 消费
queue()->later(60, new Job());                   // 延迟任务
event(new OrderPaid($order));                    // 事件分发（订阅见 Mtphp\Events）
mail()->to($addr)->subject('标题')->html($html)->send();
http()->get('https://api.x.com/v1', ['q' => 1])->json();   // 自带并发/重试/超时
paginate('users', 15)->withPath('/users');       // 分页器
collect([1,2,3])->map(fn($v) => $v * 2)->filter()->all();  // Collection
```

### 4.6 迁移 / 种子 / 计划任务

```php
// database/migrations/2026_01_01_000000_create_users.php
class CreateUsers extends \Mtphp\Migration\Migration {
    public function up(): void {
        $this->schema()->create('users', function ($t) {
            $t->id(); $t->string('email')->unique(); $t->timestamps(); $t->softDeletes();
        });
    }
    public function down(): void { $this->schema()->dropIfExists('users'); }
}
```

```bash
php bin/mtphp migrate              # 执行迁移
php bin/mtphp migrate:rollback
php bin/mtphp make:migration create_orders_table
php bin/mtphp make:model User --migration
php bin/mtphp db:seed              # database/Seeders
php bin/mtphp schedule:run         # 执行到期任务（配系统 cron 每分钟）
php bin/mtphp schedule:work        # 或常驻守护，免系统 cron
```

### 4.7 AI 能力（框架一等公民，零依赖）

```php
$answer = ai()->provider()->chat([['role'=>'user','content'=>'你好']]);
$vec    = ai()->provider()->embed('文本');          // Embeddings（自动按供应商 batch 拆分）
$agent  = ai()->agent()->tool($tool)->run('任务');   // 工具调用智能体
ai()->semanticCache()->ask($messages);               // 语义缓存
```

配置：`php bin/mtphp ai:config --provider=deepseek --key=sk-xxx`（写入 `.env`）；自检：`ai:ping`。

### 4.8 CLI 命令全景

```bash
php bin/mtphp list                 # 全部命令
php bin/mtphp serve --host=127.0.0.1 --port=8000
php bin/mtphp routes:list
php bin/mtphp make:controller UserController
php bin/mtphp make:ai --desc="用户列表接口，支持分页" --name=User --type=controller
php bin/mtphp mcp                  # MCP 服务：让 Claude/Cursor 直接"驾驶"框架
```

## 5. 编码规范

- PSR-4：`App\` 业务、`Mtphp\` 核心；类 `PascalCase`，方法/属性 `camelCase`，常量 `UPPER_SNAKE`。
- 公共方法写 PHPDoc；注释用**中文**（项目传统）；热路径避免 `__call`/`__get` 魔法。
- 错误处理用异常（统一异常处理器转友好响应）；模板输出默认 `{{ }}` 转义，防 XSS。
- 配置一律走 `config/` + `.env` 环境变量覆盖，不硬编码密钥/路径。

## 6. 硬性约束（违反即返工）

1. **商标红线**：模板引擎只能表述为「Blade 风格 · 思想借鉴 · 独立实现」；**绝不**命名为 Blade，绝不宣称兼容/仿制 Laravel / ThinkPHP；代码与文档不得出现 `Illuminate` / `Symfony` / `Think` 字样；命名空间固定 `Mtphp\` / `App\`。
2. **零依赖**：不得引入任何新的第三方 Composer 运行时依赖（框架定位如此）。Redis 客户端、HTTP 客户端、AI SDK 等框架均已内置。
3. **版权与许可**：不要改动文件版权头与 `composer.json` 的 license 字段。
4. **敏感信息**：`.env`、真实密钥、`runtime/`、`public/runtime/` 永不入库。
5. **不要改 `vendor/`**：依赖安装形态下框架核心在 vendor 内，只读。

## 7. 验证方式

- 框架源码仓库内改动：`php tests/run.php`（零依赖运行器，自动发现 `tests/*Test.php`），全绿才算通过。
- 应用项目内改动：`php -l` 语法校验 → `php -S 127.0.0.1:8080 serve.php` 起服务冒烟（或 `php bin/mtphp serve`）→ 触发相关路由验证。
- 压测（可选）：`php bin/bench.php`。

## 8. 常见坑

- **改了路由/模板不生效**：两者都有编译缓存（`runtime/cache/routes.php`、`runtime/views/`），开发期可删 `runtime/` 或确认框架检测到文件变更自动重建。
- **Windows 只能跑 FPM / 内置服务器**；Swoole 常驻模式需 Linux / WSL。
- **FPM 与 Swoole 共用业务代码**：写代码时避免把状态存到全局静态变量（常驻内存下会跨请求残留），应改用 `session()`/`cache()`。
- **CSRF 默认开启**：表单要带 `{{ csrf_field() }}`；纯 API 路由可在 `config/app.php` 的 `csrf_except` 放行。
- 模板引擎表述务必遵守第 6 条商标红线。

## 9. 延伸阅读（需要细节时再读）

- `使用手册.md`：28+ 章完整中文手册（指令/参数/示例最全）。
- `DESIGN.md`：总体设计与实现取舍。
- `LLMS.md` / `SKILL.md`：面向**框架源码仓库本身**开发的 AI 指南（改框架核心时读）。
- 在线文档：<http://mtphp.msiyu.com/docs>
- 框架自带 RAG 问答：`php bin/mtphp ai:doc --ask="你的问题"`（先 `--index` 建索引）。

## 10. 版本管理与发布约定（项目记忆）

> 本节为所有协作者与 AI 助手共享的项目约定，随仓库分发。修改版本号或发版前务必遵守。

- **版本号格式**：`vMAJOR.MINOR.PATCH`（语义化版本）。当前处于 `1.2.x` 系列，后续版本按 PATCH 位依次递增：`v1.2.1` → `v1.2.2` → …；不跳跃、不回退。
- **递增判定**：Bug 修复、兼容性修补、文档与测试补充递增 PATCH 位；新增向后兼容功能递增 MINOR 位；破坏性变更递增 MAJOR 位。
- **发版前置条件**：GitHub Actions `CI` 在 PHP 8.0 / 8.1 / 8.2 / 8.3 / 8.4 五个版本全绿，`php tests/run.php` 全通过。
- **发版流程**：更新 `CHANGELOG.md` → 提交 → 打 annotated tag（如 `git tag -a v1.2.1 -m "..."`，标签指向含本次变更的提交）→ `git push origin main` 与 `git push origin v1.2.1` → 同步 Gitee（`git push gitee main`、`git push gitee v1.2.1`）→ 用带 `Contents: Read and write` 权限的凭证创建对应的 GitHub Release。
- **最低 PHP 版本**：PHP ≥ 8.0。核心与测试代码**禁止**使用 PHP 8.1+ 才有的语法/函数/行为（如 first-class callable `foo(...)`、`array_is_list()`、`never` 返回类型、`readonly`/`enum`、反射默认可访问私有成员、`pdo_sqlite` 原生数值类型返回等）；确需使用时必须提供 8.0 兼容写法或 polyfill，并在测试夹具中对齐行为。
- **凭据安全（红线）**：GitHub PAT、各类 API Token、`.env`、真实密钥**只存本地**（如用户主目录下的私有配置文件），**严禁**写入本仓库任何文件、提交信息、Release 说明或公开发布内容；仓库内不保存任何访问令牌，需要调用 GitHub API 时由本机临时注入。

---

*本文件由框架随包分发（`ai:init` 可一键复制到你的项目根目录）。若与最新版《使用手册》冲突，以手册与代码为准。*
