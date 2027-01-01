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

	/**
	 * Alle Tabellen dieser Nextcloud, ohne die vorläufigen einer Wiederherstellung.
	 *
	 * @return list<array{0: string, 1: ?string}> Name und Speichermodul
	 */
	public function tables(): array {
		return array_values(array_filter($this->rows(
			"SELECT table_name, engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND LEFT(table_name, ?) = ? ORDER BY table_name",
			[strlen($this->prefix), $this->prefix],
		), static fn (array $row): bool => !str_starts_with($row[0], Restorer::NEW) && !str_starts_with($row[0], Restorer::OLD)));
	}

	/** Wert für eine SQL-Anweisung. Alles, was kein gültiger Text ist, wird hexadezimal übertragen. */
	public function literal(?string $value): string {
		return match (true) {
			$value === null => 'NULL',
			!mb_check_encoding($value, 'UTF-8') => '0x' . bin2hex($value),
			default => $this->pdo->quote($value),
		};
	}

	public static function quote(string $name): string {
		return '`' . str_replace('`', '``', $name) . '`';
	}

	private ?string $lock = null;

	/** Die Sperre hält die Datenbank und löst sie auch nach einem Absturz von selbst. */
	public function lock(string $name): bool {
		$lock = 'rde_nca_' . substr(hash('sha256', $name), 0, 32);
		// Kurz warten, falls der Server gerade erst die Verbindung des vorigen Aufrufs schließt.
		if ($this->rows('SELECT GET_LOCK(?, 2)', [$lock])[0][0] !== '1') {
			return false;
		}
		$this->lock = $lock;
		return true;
	}

	/** Gibt die Sperre sofort frei. Das Schließen der Verbindung allein geschieht oft erst am Ende des Aufrufs. */
	public function unlock(): void {
		if ($this->lock === null) {
			return;
		}
		try {
			$this->rows('SELECT RELEASE_LOCK(?)', [$this->lock]);
		} catch (\PDOException) {
			// Ohne Verbindung ist auch die Sperre schon weg.
		}
		$this->lock = null;
	}
}
