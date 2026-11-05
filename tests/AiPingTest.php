<?php
declare(strict_types=1);

/**
 * ai:ping 离线测试（无需真实 AI）：用假网关验证「自检成功返回 0 / API 报错返回 1」。
 */

use Mtphp\Ai\AiException;
use Mtphp\Ai\Gateway;
use Mtphp\Console\Application;
use Mtphp\Console\Commands\AiPingCommand;
use Mtphp\Testing\Assert;
use Mtphp\Testing\TestCase;

class PingFakeGateway extends Gateway
{
    private string $content;

    public function __construct(string $content)
    {
        $this->content = $content;
        parent::__construct('https://example.com/v1', 'k', 'm', [], null, []);
    }

    public function chat(array $messages, array $params = []): array
    {
        return ['role' => 'assistant', 'content' => $this->content];
    }
}

class PingThrowingGateway extends Gateway
{
    public function __construct()
    {
        parent::__construct('https://example.com/v1', 'k', 'm', [], null, []);
    }

    public function chat(array $messages, array $params = []): array
    {
        throw new AiException('boom', 401);
    }
}

class TestAiPingCommand extends AiPingCommand
{
    private Gateway $gw;

    public function setGw(Gateway $g): void
    {
        $this->gw = $g;
    }

    protected function resolveProvider(string $name): Gateway
    {
        return $this->gw;
    }
}

class AiPingTest extends TestCase
{
    public function testPingSucceedsWithValidKey(): void
    {
        $cmd = new TestAiPingCommand();
        $cmd->setApplication(new Application(''));
        $cmd->setGw(new PingFakeGateway('pong'));
        $cmd->parse(['--provider=dashscope']);
        Assert::assertSame(0, $cmd->handle(), '自检成功应返回 0');
    }

    public function testPingFailsOnApiError(): void
    {
        $cmd = new TestAiPingCommand();
        $cmd->setApplication(new Application(''));
        $cmd->setGw(new PingThrowingGateway());
        $cmd->parse(['--provider=dashscope']);
        Assert::assertSame(1, $cmd->handle(), 'API 报错应返回 1');
    }
}
