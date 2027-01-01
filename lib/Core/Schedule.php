<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Core;

/** Entscheidet, was zu einem Zeitpunkt fällig ist. Kennt weder Datenbank noch Uhr. */
final class Schedule {
	public const NOTHING = 'nothing';
	public const BACKUP = 'backup';
	public const ALARM = 'alarm';

	private const ATTEMPTS = 3;
	private const PAUSE = 600;

	/**
	 * @param string $start erste Sicherung, zum Beispiel 01:30
	 * @param string $retryUntil bis dahin sind neue Versuche erlaubt
	 * @param string $alarm ab dann fehlt die Sicherung
	 * @param list<int> $failures Zeitpunkte der gescheiterten Versuche
	 */
	public static function due(\DateTimeImmutable $now, string $start, string $retryUntil, string $alarm, ?int $lastSuccess, array $failures): string {
		$at = static fn (string $time): int => $now->setTime(...array_map(intval(...), explode(':', $time)))->getTimestamp();
		$time = $now->getTimestamp();
		if ($time < $at($start) || ($lastSuccess !== null && $lastSuccess >= $now->setTime(0, 0)->getTimestamp())) {
			return self::NOTHING;
		}
		if ($time >= $at($alarm)) {
			return self::ALARM;
		}
		$today = array_filter($failures, static fn (int $failure): bool => $failure >= $at($start));
		// Der erste Versuch darf auch später beginnen, etwa wenn der Cronjob verspätet kommt.
		if ($today === []) {
			return self::BACKUP;
		}
		return count($today) < self::ATTEMPTS && $time <= $at($retryUntil) && $time - max($today) >= self::PAUSE ? self::BACKUP : self::NOTHING;
	}
}
