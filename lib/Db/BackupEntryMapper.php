<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<BackupEntry> */
class BackupEntryMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'rde_nca_backup', BackupEntry::class);
	}

	/** @throws \OCP\AppFramework\Db\DoesNotExistException */
	public function find(int $id): BackupEntry {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($query);
	}

	/** @return list<BackupEntry> neueste zuerst */
	public function byStatus(string ...$status): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC');
		if ($status !== []) {
			$query->where($query->expr()->in('status', $query->createNamedParameter($status, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		return $this->findEntities($query);
	}
}
