<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** @template-extends QBMapper<SortEntry> */
class SortEntryMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'rde_nca_sort', SortEntry::class);
	}

	/** @throws \OCP\AppFramework\Db\DoesNotExistException auch bei Vorgängen anderer Konten */
	public function find(int $id, string $userId): SortEntry {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('id', $query->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('user_id', $query->createNamedParameter($userId)));
		return $this->findEntity($query);
	}

	/** @return list<SortEntry> neueste zuerst, ab $before rückwärts */
	public function page(string $userId, int $limit, ?int $before): array {
		$query = $this->db->getQueryBuilder();
		$query->select('*')->from($this->getTableName())
			->where($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		if ($before !== null) {
			$query->andWhere($query->expr()->lt('id', $query->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		}
		return $this->findEntities($query);
	}
}
