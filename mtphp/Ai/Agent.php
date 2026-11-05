<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

/**
 * AI 智能体（Agent）：规划 → 调用工具 → 观察结果 → 再规划 的自主循环
 *
 * 基于大模型的函数调用（tool calling）能力，把 Mtphp\Ai\ToolRegistry 里的
 * 工具暴露给模型，模型决定何时调用、传什么参数；Agent 执行后把结果回填，
 * 直到模型不再调用工具、直接给出最终答复。天然契合 mtphp 已有的各类业务接口。
 *
 * 新增能力：
 *   - 可配置系统提示词（构造 options['system_prompt'] 或 withSystemPrompt()）；
 *   - 多轮记忆：run() 之间自动保留对话历史（remember() 预载 / reset() 清空），
 *     实现连续对话上下文；可用 options['memory_limit'] 限制历史条数避免窗口溢出。
 *
 * 用法：
 *   $agent = ai()->agent($registry)->withSystemPrompt('你是运维助手');
 *   $agent->run('把订单 123 改成已发货');
 *   $agent->run('再查一下它的物流');   // 带上一轮记忆
 */
class Agent
{
    protected Gateway $gateway;
    protected ToolRegistry $tools;
    /** @var array<string,mixed> */
    protected array $options;
    protected ?string $systemPrompt = null;
    /** @var list<array{role:string,content?:string}> 跨 run 的多轮记忆（不含 system） */
    protected array $history = [];

    /**
     * @param array<string,mixed> $options max_iterations（默认 6）/ system_prompt / memory_limit
     */
    public function __construct(Gateway $gateway, ToolRegistry $tools, array $options = [])
    {
        $this->gateway = $gateway;
        $this->tools   = $tools;
        $this->options = $options;
        if (isset($options['system_prompt']) && is_string($options['system_prompt'])) {
            $this->systemPrompt = $options['system_prompt'];
        }
    }

    /**
     * 设置/覆盖系统提示词（链式）。
     */
    public function withSystemPrompt(string $prompt): self
    {
        $this->systemPrompt = $prompt;
        return $this;
    }

    /**
     * 清空多轮记忆。
     */
    public function reset(): self
    {
        $this->history = [];
        return $this;
    }

    /**
     * 预载入历史消息（多轮记忆），仅接受含 role 的数组。
     *
     * @param list<array{role:string,content?:string}> $messages
     */
    public function remember(array $messages): self
    {
        foreach ($messages as $m) {
            if (is_array($m) && isset($m['role'])) {
                $this->history[] = $m;
            }
        }
        return $this;
    }

    /**
     * 获取当前多轮记忆。
     *
     * @return list<array{role:string,content?:string}>
     */
    public function history(): array
    {
        return $this->history;
    }

    /**
     * 运行智能体，返回最终文本答复。自动把本轮问答追加到多轮记忆。
     *
     * @param list<string> $context 前置上下文（作为一条用户消息拼接在任务之前）
     */
    public function run(string $task, array $context = []): string
    {
        $turn    = $this->buildTurn($task, $context);
        $messages = $this->buildMessages($turn);
        $answer  = $this->loop($messages, null);
        $this->commitTurn($turn, $answer);
        return $answer;
    }

    /**
     * 流式运行：最终答复逐字回调 $onToken。中间的工具调用轮次不流式。
     *
     * @param list<string> $context
     * @param callable(string):void $onToken
     */
    public function runStream(string $task, array $context, callable $onToken): string
    {
        $turn    = $this->buildTurn($task, $context);
        $messages = $this->buildMessages($turn);
        $answer  = $this->loop($messages, $onToken);
        $this->commitTurn($turn, $answer);
        return $answer;
    }

    /**
     * 组装本轮用户消息（context 前置 + 任务）。
     *
     * @param list<string> $context
     * @return list<array{role:string,content:string}>
     */
    protected function buildTurn(string $task, array $context): array
    {
        $turn = [];
        if ($context !== []) {
            $turn[] = ['role' => 'user', 'content' => implode("\n", $context)];
        }
        $turn[] = ['role' => 'user', 'content' => $task];
        return $turn;
    }

    /**
     * 拼接完整消息：system + 历史记忆 + 本轮。
     *
     * @param list<array{role:string,content:string}> $turn
     * @return list<array{role:string,content?:string}>
     */
    protected function buildMessages(array $turn): array
    {
        return array_merge([['role' => 'system', 'content' => $this->systemPrompt()]], $this->history, $turn);
    }

    /**
     * 把本轮问答写入多轮记忆（并按 memory_limit 裁剪）。
     *
     * @param list<array{role:string,content:string}> $turn
     */
    protected function commitTurn(array $turn, string $answer): void
    {
        foreach ($turn as $m) {
            $this->history[] = $m;
        }
        $this->history[] = ['role' => 'assistant', 'content' => $answer];

        $limit = (int) ($this->options['memory_limit'] ?? 0);
        if ($limit > 0 && count($this->history) > $limit) {
            $this->history = array_slice($this->history, -$limit);
        }
    }

    /**
     * 规划 → 工具 → 观察 的自主循环（就地修改 $messages）。
     *
     * @param list<array{role:string,content?:string}> $messages
     * @param callable(string):void|null $onToken 为 null 时不流式
     */
    protected function loop(array &$messages, ?callable $onToken): string
    {
        $tools = $this->tools->toSchemas();
        $max   = (int) ($this->options['max_iterations'] ?? 6);

        for ($i = 0; $i < $max; $i++) {
            $msg = $this->gateway->chat($messages, ['tools' => $tools, 'tool_choice' => 'auto']);
            $messages[] = $msg;

            $calls = $msg['tool_calls'] ?? [];
            if ($calls === []) {
                // 终态：模型不再调用工具
                if ($onToken !== null) {
                    // 去掉刚追加的（空内容）助手消息，重新流式生成最终答复
                    array_pop($messages);
                    return $this->gateway->stream($messages, $onToken);
                }
                return $msg['content'] ?? '';
            }

            foreach ($calls as $tc) {
                $name = (string) ($tc['function']['name'] ?? '');
                $args = json_decode($tc['function']['arguments'] ?? '{}', true);
                $args = is_array($args) ? $args : [];
                $result = $this->safeExecute($name, $args);
                $messages[] = [
                    'role'         => 'tool',
                    'tool_call_id' => (string) ($tc['id'] ?? ''),
                    'content'      => is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_UNICODE),
                ];
            }
        }

        // 超过最大轮次：让模型基于现有上下文收尾
        $final = $this->gateway->chat($messages);
        return $final['content'] ?? '(达到最大迭代次数，未取得最终结论)';
    }

    protected function safeExecute(string $name, array $args): mixed
    {
        try {
            if (!$this->tools->has($name)) {
                return '工具不存在：' . $name;
            }
            return $this->tools->execute($name, $args);
        } catch (\Throwable $e) {
            return '工具执行出错：' . $e->getMessage();
        }
    }

    protected function systemPrompt(): string
    {
        if ($this->systemPrompt !== null && $this->systemPrompt !== '') {
            return $this->systemPrompt;
        }
        $lines = ["你是一个能调用工具的智能体，请用中文思考与回答。"];
        $lines[] = "可用工具：";
        foreach ($this->tools->toSchemas() as $t) {
            $lines[] = "- {$t['function']['name']}：{$t['function']['description']}";
        }
        $lines[] = "请按需调用工具获取信息，最后给出明确结论。";
        return implode("\n", $lines);
    }
}
