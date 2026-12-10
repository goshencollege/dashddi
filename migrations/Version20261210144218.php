<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210144218 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add netevents capture toggle and last-received timestamp to clearpass_server';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE clearpass_server ADD capture_netevents TINYINT DEFAULT 0 NOT NULL, ADD last_netevent_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE clearpass_server DROP capture_netevents, DROP last_netevent_at');
    }
}
