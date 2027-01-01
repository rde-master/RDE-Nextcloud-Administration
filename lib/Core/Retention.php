<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Core;

/** Behält die jeweils neueste Sicherung von 7 Tagen, 4 Wochen und 12 Monaten. */
final class Retention {
	private const RULES = ['Y-m-d' => 7, 'o-W' => 4, 'Y-m' => 12];

	/**
	 * @param array<int, int> $times Zeitstempel je ID
	 * @return list<int> IDs, die gelöscht werden dürfen
	 */
	public static function expired(array $times, \DateTimeZone $zone): array {
		arsort($times);
		$keep = [];
		foreach (self::RULES as $format => $count) {
			$periods = [];
			foreach ($times as $id => $time) {
				$period = (new \DateTimeImmutable('@' . $time))->setTimezone($zone)->format($format);
				if (!isset($periods[$period]) && count($periods) < $count) {
					$periods[$period] = true;
					$keep[$id] = true;
				}
			}
		}
		return array_keys(array_diff_key($times, $keep));
	}
}
