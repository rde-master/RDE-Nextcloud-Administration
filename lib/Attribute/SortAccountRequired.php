<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Attribute;

use Attribute;

/** Die Methode darf nur das in den Einstellungen festgelegte Sortierkonto aufrufen. */
#[Attribute(Attribute::TARGET_METHOD)]
final class SortAccountRequired {
}
