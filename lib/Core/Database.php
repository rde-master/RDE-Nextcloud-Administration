<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Core;

/** Eigene Verbindung zu MySQL oder MariaDB mit den Angaben aus der config.php. */
final class Database {
	public readonly \PDO $pdo;
	public readonly string $prefix;

	/** @param array<string, mixed> $config dbhost, dbport, dbname, dbuser, dbpassword, dbtableprefix, dbdriveroptions */
	public function __construct(#[\SensitiveParameter] array $config) {
		$this->prefix = (string)($config['dbtableprefix'] ?? 'oc_');
		if (!preg_match('/^\w{0,32}$/', $this->prefix)) {
			throw new BackupException('Das Tabellenpräfix der Nextcloud enthält unerwartete Zeichen.');
		}
		// PHP 8.5 hat die Namen der Optionen geändert, PHP 8.3 kennt nur die alten.
		$unbuffered = class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
		try {
			$this->pdo = new \PDO(self::dsn($config), (string)($config['dbuser'] ?? ''), (string)($config['dbpassword'] ?? ''), [
				\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
				\PDO::ATTR_EMULATE_PREPARES => true,
				\PDO::ATTR_STRINGIFY_FETCHES => true,
				$unbuffered => false,
			] + (array)($config['dbdriveroptions'] ?? []));
		} catch (\PDOException $e) {
			throw new BackupException('Keine Verbindung zur Datenbank (Fehler ' . $e->getCode() . ').');
		}
		// Zeitstempel unverändert übertragen und Nullen in Zählspalten erhalten.
		$this->pdo->exec("SET SESSION time_zone = '+00:00', sql_mode = 'NO_AUTO_VALUE_ON_ZERO', net_write_timeout = 600, wait_timeout = 3600");
	}

	private static function dsn(array $config): string {
		$host = (string)($config['dbhost'] ?? 'localhost');
		$port = (string)($config['dbport'] ?? '');
		$dsn = 'mysql:charset=utf8mb4;dbname=' . $config['dbname'];
		if (preg_match('/^(.*):(\/.*|\d+)$/', $host, $match) && !str_contains($match[1], '::')) {
			$host = $match[1];
			if ($match[2][0] === '/') {
				return $dsn . ';unix_socket=' . $match[2];
			}
			$port = $match[2];
		}
		return $dsn . ';host=' . trim($host, '[]') . ($port === '' ? '' : ';port=' . $port);
	}

	/** @return list<list<?string>> */
	public function rows(string $sql, array $parameters = []): array {
		$statement = $this->pdo->prepare($sql);
		$statement->execute($parameters);
		return $statement->fetchAll(\PDO::FETCH_NUM);
	}

	public static function quote(string $name): string {
		return '`' . str_replace('`', '``', $name) . '`';
	}

	/** Die Sperre hält die Datenbank und löst sie auch nach einem Absturz von selbst. */
	public function lock(string $name): bool {
		return $this->rows('SELECT GET_LOCK(?, 0)', ['rde_nca_' . substr(hash('sha256', $name), 0, 32)])[0][0] === '1';
	}
}
