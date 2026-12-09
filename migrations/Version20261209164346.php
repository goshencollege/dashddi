<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261209164346 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add clearpass_netevent_capture table for raw ClearPass netevents payloads';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE clearpass_netevent_capture (id INT AUTO_INCREMENT NOT NULL, received_at DATETIME NOT NULL, client_ip VARCHAR(45) DEFAULT NULL, method VARCHAR(10) NOT NULL, uri VARCHAR(2048) NOT NULL, content_type VARCHAR(255) DEFAULT NULL, headers JSON NOT NULL, body LONGTEXT NOT NULL, body_encoding VARCHAR(10) NOT NULL, body_size INT NOT NULL, truncated TINYINT NOT NULL, INDEX idx_clearpass_netevent_capture_received (received_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE clearpass_netevent_capture');
    }
}
