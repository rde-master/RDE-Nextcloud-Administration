<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Db;

use OCP\AppFramework\Db\Entity;
use OCP\DB\Types;

/**
 * @method string getStatus()
 * @method void setStatus(string $value)
 * @method ?string getName()
 * @method void setName(?string $value)
 * @method ?int getFileId()
 * @method void setFileId(?int $value)
 * @method ?int getSize()
 * @method void setSize(?int $value)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $value)
 * @method ?int getVerifiedAt()
 * @method void setVerifiedAt(?int $value)
 * @method ?int getSeconds()
 * @method void setSeconds(?int $value)
 * @method ?string getNcVersion()
 * @method void setNcVersion(?string $value)
 * @method ?string getPasswordId()
 * @method void setPasswordId(?string $value)
 * @method int getKeep()
 * @method void setKeep(int $value)
 * @method ?string getError()
 * @method void setError(?string $value)
 */
final class BackupEntry extends Entity implements \JsonSerializable {
	/** läuft gerade, oder wurde mittendrin abgebrochen */
	public const RUNNING = 'running';
	/** liegt am Ziel, ist aber noch nicht geprüft */
	public const WRITTEN = 'written';
	public const OK = 'ok';
	public const FAILED = 'failed';

	protected $status = '';
	protected $name;
	protected $fileId;
	protected $size;
	protected $createdAt = 0;
	protected $verifiedAt;
	protected $seconds;
	protected $ncVersion;
	protected $passwordId;
	protected $keep = 0;
	protected $error;

	public function __construct() {
		foreach (['fileId', 'size', 'createdAt', 'verifiedAt'] as $field) {
			$this->addType($field, Types::BIGINT);
		}
		$this->addType('seconds', Types::INTEGER);
		$this->addType('keep', Types::INTEGER);
	}

	public function jsonSerialize(): array {
		return [
			'id' => (int)$this->getId(),
			'status' => $this->getStatus(),
			'name' => $this->getName(),
			'fileId' => $this->getFileId(),
			'size' => $this->getSize(),
			'createdAt' => $this->getCreatedAt(),
			'verifiedAt' => $this->getVerifiedAt(),
			'seconds' => $this->getSeconds(),
			'ncVersion' => $this->getNcVersion(),
			'passwordId' => $this->getPasswordId(),
			'keep' => $this->getKeep() === 1,
			'error' => $this->getError(),
		];
	}
}
