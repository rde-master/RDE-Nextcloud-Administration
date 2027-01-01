<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Migration;

use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

final class Version000300Date20270101010000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, \Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('rde_nca_backup')) {
			return null;
		}
		$table = $schema->createTable('rde_nca_backup');
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
		$table->addColumn('status', Types::STRING, ['length' => 16, 'notnull' => true]);
		$table->addColumn('name', Types::STRING, ['length' => 250, 'notnull' => false]);
		$table->addColumn('file_id', Types::BIGINT, ['notnull' => false]);
		$table->addColumn('size', Types::BIGINT, ['notnull' => false]);
		$table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
		$table->addColumn('verified_at', Types::BIGINT, ['notnull' => false]);
		$table->addColumn('seconds', Types::INTEGER, ['notnull' => false]);
		$table->addColumn('nc_version', Types::STRING, ['length' => 32, 'notnull' => false]);
		$table->addColumn('password_id', Types::STRING, ['length' => 16, 'notnull' => false]);
		$table->addColumn('keep', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
		$table->addColumn('error', Types::TEXT, ['notnull' => false]);
		$table->setPrimaryKey(['id']);
		$table->addIndex(['created_at'], 'rde_nca_backup_time');
		return $schema;
	}
}
