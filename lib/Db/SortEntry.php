<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Db;

use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * Ein Vorgang im Verlauf. Pfade gelten ab dem Dateiordner des Kontos.
 *
 * @method string getUserId()
 * @method void setUserId(string $value)
 * @method int getFileId()
 * @method void setFileId(int $value)
 * @method int getOldFolderId()
 * @method void setOldFolderId(int $value)
 * @method string getOldPath()
 * @method void setOldPath(string $value)
 * @method string getNewPath()
 * @method void setNewPath(string $value)
 * @method string getTagsAdded()
 * @method void setTagsAdded(string $value)
 * @method string getTagsRemoved()
 * @method void setTagsRemoved(string $value)
 * @method string getTagsFailed()
 * @method void setTagsFailed(string $value)
 * @method ?int getCreatedFolderId()
 * @method void setCreatedFolderId(?int $value)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $value)
 * @method ?int getUndoneAt()
 * @method void setUndoneAt(?int $value)
 */
final class SortEntry extends Entity implements \JsonSerializable {
	protected $userId = '';
	protected $fileId = 0;
	protected $oldFolderId = 0;
	protected $oldPath = '';
	protected $newPath = '';
	// Entity speichert nur Werte, die vom Startwert abweichen. Auch eine leere Liste muss geschrieben werden.
	protected $tagsAdded = '';
	protected $tagsRemoved = '';
	protected $tagsFailed = '';
	protected $createdFolderId;
	protected $createdAt = 0;
	protected $undoneAt;

	public function __construct() {
		foreach (['fileId', 'oldFolderId', 'createdFolderId', 'createdAt', 'undoneAt'] as $field) {
			$this->addType($field, Types::BIGINT);
		}
	}

	/** @return list<array{id: string, name: string}> */
	public function added(): array {
		return json_decode($this->getTagsAdded(), true, 8, JSON_THROW_ON_ERROR);
	}

	/** @return list<array{id: string, name: string}> */
	public function removed(): array {
		return json_decode($this->getTagsRemoved(), true, 8, JSON_THROW_ON_ERROR);
	}

	/** @return list<array{id: string, name: string}> */
	public function failed(): array {
		return json_decode($this->getTagsFailed(), true, 8, JSON_THROW_ON_ERROR);
	}

	/** @param array{added: array, removed: array, failed: array} $tags je eine Liste aus {id, name} */
	public function recordTags(array $tags): void {
		$this->setTagsAdded(json_encode($tags['added'], JSON_THROW_ON_ERROR));
		$this->setTagsRemoved(json_encode($tags['removed'], JSON_THROW_ON_ERROR));
		$this->setTagsFailed(json_encode($tags['failed'], JSON_THROW_ON_ERROR));
	}

	public function jsonSerialize(): array {
		$names = static fn (array $tags): array => array_column($tags, 'name');
		return [
			'id' => (int)$this->getId(),
			'oldPath' => $this->getOldPath(),
			'newPath' => $this->getNewPath(),
			'tags' => $names($this->added()),
			'removedTags' => $names($this->removed()),
			'failedTags' => $names($this->failed()),
			'createdAt' => $this->getCreatedAt(),
			'undoneAt' => $this->getUndoneAt(),
		];
	}
}
