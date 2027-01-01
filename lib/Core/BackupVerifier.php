<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Core;

/** Prüft eine Sicherung vollständig: Aufbau, Zeilenzahlen und Prüfsummen. */
final class BackupVerifier {
	/**
	 * @param resource $stream
	 * @return array<string, mixed> das Inhaltsverzeichnis
	 */
	public static function verify($stream, #[\SensitiveParameter] string $password): array {
		$tables = [];
		$current = null;
		$index = null;
		$config = null;
		$error = new BackupException('Der Inhalt der Sicherung passt nicht zum Inhaltsverzeichnis.');
		foreach ((new BackupReader($stream))->records($password) as [$type, $payload]) {
			if ($index !== null) {
				throw $error;
			}
			switch ($type) {
				case BackupFormat::META:
					break;
				case BackupFormat::TABLE:
					$table = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
					$current = ['name' => $table['name'], 'rows' => 0, 'columns' => count($table['columns']), 'hash' => hash_init('sha256')];
					break;
				case BackupFormat::ROWS:
					if ($current === null) {
						throw $error;
					}
					hash_update($current['hash'], $payload);
					foreach (BackupFormat::unpackRows($payload, $current['columns']) as $_) {
						$current['rows']++;
					}
					break;
				case BackupFormat::TABLE_END:
					if ($current === null) {
						throw $error;
					}
					$tables[] = ['name' => $current['name'], 'rows' => $current['rows'], 'sha256' => hash_final($current['hash'])];
					$current = null;
					break;
				case BackupFormat::CONFIG:
					$config = hash('sha256', $payload);
					break;
				case BackupFormat::INDEX:
					$index = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
					break;
				default:
					throw new BackupException('Die Sicherung enthält unbekannte Daten.');
			}
		}
		if ($index === null || $current !== null || $index['tables'] !== $tables || $index['config'] !== $config) {
			throw $error;
		}
		return $index;
	}
}
