<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261129010457 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The database deletes a customer cart and its lines, User has no inverse side on Cart any more';
    }

    public function up(Schema $schema): void
    {
        // Le côté inverse User::cart, qui portait la cascade de l'ORM, est retiré : la base prend le relais
        $this->addSql('ALTER TABLE cart DROP CONSTRAINT fk_ba388b7a76ed395');
        $this->addSql('ALTER TABLE cart ADD CONSTRAINT FK_BA388B7A76ED395 FOREIGN KEY (user_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE cart_line DROP CONSTRAINT fk_3ef1b4cf1ad5cdbf');
        $this->addSql('ALTER TABLE cart_line ADD CONSTRAINT FK_3EF1B4CF1AD5CDBF FOREIGN KEY (cart_id) REFERENCES cart (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cart DROP CONSTRAINT FK_BA388B7A76ED395');
        $this->addSql('ALTER TABLE cart ADD CONSTRAINT fk_ba388b7a76ed395 FOREIGN KEY (user_id) REFERENCES "user" (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE cart_line DROP CONSTRAINT FK_3EF1B4CF1AD5CDBF');
        $this->addSql('ALTER TABLE cart_line ADD CONSTRAINT fk_3ef1b4cf1ad5cdbf FOREIGN KEY (cart_id) REFERENCES cart (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
    }
}
