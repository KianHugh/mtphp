<?php
declare(strict_types=1);

// 版权所有 (c) 武汉麦麦心选网络科技有限公司

namespace Mtphp\Database;

/**
 * 多结果集连接能力（可选契约）
 *
 * 存储过程 / 批处理语句常返回多个结果集：
 *   - SQL Server 的 exec / call 可返回多个结果集；
 *   - MySQL 的多语句也可能有多个结果集；
 *   - PostgreSQL 的函数返回集结果集。
 *
 * 实现本接口的连接会把每个结果集收集起来返回：
 *   [ 结果集1的行数组, 结果集2的行数组, ... ]
 *
 * 设计说明：本接口独立于 Connector 契约，是为了不破坏既有第三方 Connector 实现
 * （新增接口方法会导致所有实现类编译失败）。调用方通过 method_exists / instanceof
 * 判断能力，未实现时框架回退为「单结果集包一层」的语义。
 */
interface MultiResultConnector
{
    /**
     * 执行查询并返回【全部结果集】
     *
     * @return list<list<array<string,mixed>>>
     */
    public function selectSets(string $sql, array $bindings = []): array;
}
