<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210150446 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add clearpass_auth_log.cppm_session_id (ClearPass request ID from netevents)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE clearpass_auth_log ADD cppm_session_id VARCHAR(64) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_clearpass_auth_cppm_session ON clearpass_auth_log (clearpass_server_id, cppm_session_id)');
        // Rows netevents created before this column existed are keyed by the request ID.
        $this->addSql("UPDATE clearpass_auth_log SET cppm_session_id = session_id WHERE session_id REGEXP '^R[0-9a-fA-F]+-[0-9a-fA-F]+-[0-9a-fA-F]+$'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_clearpass_auth_cppm_session ON clearpass_auth_log');
        $this->addSql('ALTER TABLE clearpass_auth_log DROP cppm_session_id');
    }
}
