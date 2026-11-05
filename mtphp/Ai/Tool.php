<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

/**
 * Agent 工具定义
 *
 * 描述一个可被大模型调用的“函数”：名称、用途说明、入参 JSON Schema，以及
 * 实际执行逻辑（handler 接收关联数组参数，返回可序列化结果）。
 */
class Tool
{
    public string $name;
    public string $description;
    /** @var array<string,mixed> JSON Schema 的 parameters 部分 */
    public array $parameters;
    /** @var callable(array<string,mixed>):mixed */
    public $handler;

    /**
     * @param callable(array<string,mixed>):mixed $handler
     */
    public function __construct(string $name, string $description, array $parameters, callable $handler)
    {
        $this->name        = $name;
        $this->description = $description;
        $this->parameters  = $parameters;
        $this->handler     = $handler;
    }
}
