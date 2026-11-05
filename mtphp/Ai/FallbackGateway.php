<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

/**
 * 多供应商故障转移网关（Fallback / Failover）
 *
 * 把多个供应商网关（如 openai → deepseek → 通义）封装成一个，对外暴露与 Gateway
 * 完全一致的 chat / embed / structured / stream 接口，可无缝替换普通 Gateway
 * 用于 Agent / SemanticCache 等场景。任一供应商失败（抛 AiException，含 429/5xx
 * 重试后仍失败）时，自动按顺序切换到下一个，直到成功或全部耗尽。
 *
 * 用法：
 *   $fb = ai()->fallback(['openai', 'deepseek', 'dashscope']);
 *   $fb->chat([['role'=>'user','content'=>'你好']]);   // 自动故障转移
 */
class FallbackGateway extends Gateway
{
    /** @var list<Gateway> 按优先顺序排列的供应商网关 */
    protected array $fallbacks = [];
    /** @var callable|null 故障转移回调：function(int $index, AiException $e) */
    protected $onFailover = null;

    /**
     * @param list<Gateway> $gateways 至少一个网关
     * @param callable|null $onFailover function(int $index, AiException $e): void
     * @throws AiException
     */
    public function __construct(array $gateways, ?callable $onFailover = null)
    {
        $first = $gateways[0] ?? null;
        if (!$first instanceof Gateway) {
            throw new AiException('FallbackGateway 至少需要一个网关');
        }
        // 父类构造仅用于持有日志器/选项等通用能力；实际请求全部代理到 $this->fallbacks
        parent::__construct('', '', '', [], null);
        $this->fallbacks  = array_values($gateways);
        $this->onFailover = $onFailover;
    }

    /**
     * 依次尝试各网关，首个成功即返回；全部失败则抛出最后一个异常。
     *
     * @template T
     * @param callable(Gateway):T $op
     * @return T
     * @throws AiException
     */
    protected function tryEach(callable $op)
    {
        $last = null;
        foreach ($this->fallbacks as $i => $gw) {
            try {
                return $op($gw);
            } catch (AiException $e) {
                $last = $e;
                if ($this->onFailover !== null) {
                    ($this->onFailover)($i, $e);
                }
                $this->log('warning', 'AI 供应商故障转移', [
                    'index'  => $i,
                    'status' => $e->getStatus(),
                    'error'  => $e->getMessage(),
                ]);
            }
        }
        throw $last ?? new AiException('所有 AI 供应商均不可用');
    }

    public function chat(array $messages, array $params = []): array
    {
        return $this->tryEach(static fn (Gateway $gw): array => $gw->chat($messages, $params));
    }

    /**
     * @param string|list<string> $input
     * @return array<int,float>|list<array<int,float>>
     */
    public function embed($input, ?string $model = null, ?int $batchSize = null)
    {
        return $this->tryEach(
            static fn (Gateway $gw) => $gw->embed($input, $model, $batchSize)
        );
    }

    public function structured(array $messages, array $schema, array $params = []): array
    {
        return $this->tryEach(
            static fn (Gateway $gw): array => $gw->structured($messages, $schema, $params)
        );
    }

    public function stream(array $messages, callable $onToken, array $params = []): string
    {
        return $this->tryEach(
            static fn (Gateway $gw): string => $gw->stream($messages, $onToken, $params)
        );
    }
}
