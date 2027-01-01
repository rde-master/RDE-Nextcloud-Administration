<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Command;

use OCA\RdeNextcloudAdministration\Core\BackupException;
use OCA\RdeNextcloudAdministration\Db\BackupEntry;
use OCA\RdeNextcloudAdministration\Service\BackupService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class BackupCommand extends Command {
	public function __construct(
		private readonly BackupService $backup,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rde:backup')->setDescription('Sichert die Datenbank jetzt und prüft die Sicherung');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$entry = $this->backup->runNow();
		} catch (BackupException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return self::FAILURE;
		}
		if ($entry->getStatus() !== BackupEntry::OK) {
			$output->writeln('<error>' . $entry->getError() . '</error>');
			return self::FAILURE;
		}
		$output->writeln('Gesichert und geprüft: ' . $entry->getName());
		return self::SUCCESS;
	}
}
