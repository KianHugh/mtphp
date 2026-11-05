<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Ai;

/**
 * 内存向量存储（不落盘）
 *
 * 用于单元测试、CLI 一次性检索、以及无持久化需求的场景。
 */
class ArrayVectorStore extends AbstractFlatVectorStore
{
    // load / persist 均为空操作（父类默认）。
}
