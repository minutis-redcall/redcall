<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Activity timestamps on RedCall users, to spot accounts of people who left:
 * last authenticated request and last communication sent. The latter is
 * backfilled from the communications history.
 */
final class Version20261205120000 extends AbstractMigration
{
    public function getDescription() : string
    {
        return 'Add user.last_seen_at and user.last_triggered_at (backfilled from communication)';
    }

    public function up(Schema $schema) : void
    {
        $this->addSql('ALTER TABLE user ADD last_seen_at DATETIME DEFAULT NULL, ADD last_triggered_at DATETIME DEFAULT NULL');
        $this->addSql('UPDATE user u INNER JOIN (SELECT user_id, MAX(created_at) AS last_at FROM communication WHERE user_id IS NOT NULL GROUP BY user_id) c ON c.user_id = u.id SET u.last_triggered_at = c.last_at');
    }

    public function down(Schema $schema) : void
    {
        $this->addSql('ALTER TABLE user DROP last_seen_at, DROP last_triggered_at');
    }
}
