<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

/**
 * AI 组件异常（网络失败、API 错误、解析失败等统一抛出）
 */
class AiException extends \RuntimeException
{
    /** @var int HTTP 状态码（网络/接口层）；非 HTTP 错误为 0 */
    protected int $status;

    /** @var string 原始响应体（便于排查） */
    protected string $raw;

    public function __construct(string $message, int $status = 0, string $raw = '', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->status = $status;
        $this->raw    = $raw;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getRaw(): string
    {
        return $this->raw;
    }
}
