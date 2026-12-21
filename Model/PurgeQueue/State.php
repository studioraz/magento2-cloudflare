<?php

declare(strict_types=1);

namespace SR\Cloudflare\Model\PurgeQueue;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/** Only limiter state and unfinished retry counters live here. The messages stay in Magento MQ. */
class State extends AbstractDb
{
    protected function _construct()
    {
        $this->_init('studioraz_cloudflare_purge_state', 'state_key');
    }

    /** Do not perform network I/O or sleep inside this transaction. */
    public function atomic(callable $work): mixed
    {
        $db = $this->getConnection();
        $db->beginTransaction();
        try {
            $result = $work($db);
            $db->commit();
            return $result;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    /** Serialize all reservations on the same row, including the first one on a fresh install. */
    public function updateBudget(callable $update): float
    {
        return $this->atomic(function (AdapterInterface $db) use ($update): float {
            $table = $this->getMainTable();
            $db->insertOnDuplicate($table, ['state_key' => 'api', 'payload' => '{}'], ['state_key']);
            $row = $db->fetchRow($db->select()->from($table, ['payload', 'now' => new \Zend_Db_Expr(
                'UNIX_TIMESTAMP(NOW(6))'
            )])->where('state_key = ?', 'api')->forUpdate(true));
            $budget = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            $wait = $update($budget, (float) $row['now']);
            $db->update($table, ['payload' => json_encode($budget, JSON_THROW_ON_ERROR)], ['state_key = ?' => 'api']);
            return $wait;
        });
    }

    /** @return array<string,array{attempts:int,due:float,failed?:bool}> */
    public function retries(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $db = $this->getConnection();
        $rows = $db->fetchPairs($db->select()->from($this->getMainTable(), ['state_key', 'payload'])
            ->where('state_key IN (?)', $ids));
        return array_map(static fn(string $json) => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $rows);
    }

    public function remember(array $retries): void
    {
        $rows = [];
        foreach ($retries as $id => $state) {
            $rows[] = ['state_key' => $id, 'payload' => json_encode($state, JSON_THROW_ON_ERROR)];
        }
        if ($rows) {
            $this->getConnection()->insertOnDuplicate($this->getMainTable(), $rows, ['payload']);
        }
    }

    public function forget(array $ids): void
    {
        if ($ids) {
            $this->getConnection()->delete($this->getMainTable(), ['state_key IN (?)' => $ids]);
        }
    }
}
