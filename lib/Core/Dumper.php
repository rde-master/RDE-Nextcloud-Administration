<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Core;

/** Schreibt alle Nextcloud-Tabellen aus einer einzigen Momentaufnahme. */
final class Dumper {
	private const ROWS_BYTES = 524288;

	/**
	 * @param array<string, scalar> $meta
	 * @param \Closure(): void $checkTime wirft eine BackupException, wenn die Zeit nicht reicht
	 */
	public static function dump(Database $database, BackupWriter $writer, string $configFile, array $meta, \Closure $checkTime): void {
		$pdo = $database->pdo;
		$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
		$pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');

		$tables = self::tables($database);
		$writer->record(BackupFormat::META, json_encode($meta, JSON_THROW_ON_ERROR));
		$index = [];
		foreach ($tables as $table) {
			$index[] = self::table($database, $writer, $table, $checkTime);
		}
		if (self::tables($database) !== $tables) {
			throw new BackupException('Während der Sicherung haben sich Tabellen geändert, zum Beispiel durch ein Update.');
		}
		$pdo->exec('COMMIT');

		$config = @file_get_contents($configFile);
		if ($config === false || $config === '') {
			throw new BackupException('Die config.php ist nicht lesbar.');
		}
		$writer->record(BackupFormat::CONFIG, $config);
		$writer->record(BackupFormat::INDEX, json_encode($meta + ['tables' => $index, 'config' => hash('sha256', $config)], JSON_THROW_ON_ERROR));
		$writer->finish();
	}

	/** @return list<string> vollständige Namen */
	private static function tables(Database $database): array {
		$rows = $database->rows(
			"SELECT table_name, engine FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND LEFT(table_name, ?) = ? ORDER BY table_name",
			[strlen($database->prefix), $database->prefix],
		);
		if ($rows === []) {
			throw new BackupException('In der Datenbank wurden keine Nextcloud-Tabellen gefunden.');
		}
		foreach ($rows as [$name, $engine]) {
			// Nur InnoDB nimmt an der Momentaufnahme teil. Alles andere wäre stillschweigend unstimmig.
			if (strcasecmp((string)$engine, 'InnoDB') !== 0) {
				throw new BackupException("Die Tabelle $name verwendet $engine statt InnoDB. Damit ist keine stimmige Sicherung möglich.");
			}
		}
		return array_column($rows, 0);
	}

	private static function table(Database $database, BackupWriter $writer, string $table, \Closure $checkTime): array {
		$name = substr($table, strlen($database->prefix));
		$quoted = Database::quote($table);
		$columns = array_column($database->rows('SHOW COLUMNS FROM ' . $quoted), 0);
		$writer->record(BackupFormat::TABLE, json_encode([
			'name' => $name,
			'columns' => $columns,
			'create' => $database->rows('SHOW CREATE TABLE ' . $quoted)[0][1],
		], JSON_THROW_ON_ERROR));

		$hash = hash_init('sha256');
		$count = 0;
		$buffer = '';
		$flush = static function () use (&$buffer, $hash, $writer, $checkTime): void {
			if ($buffer !== '') {
				hash_update($hash, $buffer);
				$writer->record(BackupFormat::ROWS, $buffer);
				$buffer = '';
			}
			$checkTime();
		};
		// Ohne Puffer: Die Zeilen kommen nacheinander, nie die ganze Tabelle auf einmal.
		$statement = $database->pdo->query('SELECT ' . implode(', ', array_map(Database::quote(...), $columns)) . ' FROM ' . $quoted);
		while (($row = $statement->fetch(\PDO::FETCH_NUM)) !== false) {
			$buffer .= BackupFormat::packRow($row);
			$count++;
			if (strlen($buffer) >= self::ROWS_BYTES) {
				$flush();
			}
		}
		$statement->closeCursor();
		$flush();
		$entry = ['name' => $name, 'rows' => $count, 'sha256' => hash_final($hash)];
		$writer->record(BackupFormat::TABLE_END, json_encode($entry, JSON_THROW_ON_ERROR));
		return $entry;
	}
}
