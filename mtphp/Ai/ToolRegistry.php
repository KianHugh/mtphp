<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

/**
 * 工具注册表（Agent 的工具箱）
 *
 * 收集 Tool，对外导出 OpenAI 工具调用协议所需的 schemas，并负责按名执行。
 */
class ToolRegistry
{
    /** @var array<string,Tool> */
    protected array $tools = [];

    public function register(Tool $tool): self
    {
        $this->tools[$tool->name] = $tool;
        return $this;
    }

    /**
     * 便捷登记：用闭包作为 handler。
     *
     * @param callable(array<string,mixed>):mixed $handler
     */
    public function registerCallable(
        string $name,
        string $description,
        array $parameters,
        callable $handler
    ): self {
        return $this->register(new Tool($name, $description, $parameters, $handler));
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    public function get(string $name): Tool
    {
        if (!isset($this->tools[$name])) {
            throw new AiException('未知工具：' . $name);
        }
        return $this->tools[$name];
    }

    /**
     * 执行工具，返回结果（字符串或数组皆可，会自动 JSON 化回填给模型）。
     *
     * @param array<string,mixed> $args
     * @return mixed
     */
    public function execute(string $name, array $args)
    {
        return ($this->tools[$name]->handler)($args);
    }

    /**
     * 导出 OpenAI 工具调用协议所需的 tools 数组。
     *
     * @return list<array{type:string,function:array{name:string,description:string,parameters:array}}>
     */
    public function toSchemas(): array
    {
        $out = [];
        foreach ($this->tools as $t) {
            $out[] = [
                'type'     => 'function',
                'function' => [
                    'name'        => $t->name,
                    'description' => $t->description,
                    'parameters'  => $t->parameters,
                ],
            ];
        }
        return $out;
    }
}
