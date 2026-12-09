<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261209130655 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ventes par marque : marque figée sur la ligne de panier, marque et catégorie figées sur la ligne de commande';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE cart_line ADD product_brand_snapshot VARCHAR(100) DEFAULT NULL');
        $this->addSql('ALTER TABLE order_line ADD product_brand VARCHAR(100) DEFAULT NULL');
        $this->addSql('ALTER TABLE order_line ADD product_category VARCHAR(100) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE cart_line DROP product_brand_snapshot');
        $this->addSql('ALTER TABLE order_line DROP product_brand');
        $this->addSql('ALTER TABLE order_line DROP product_category');
    }
}
