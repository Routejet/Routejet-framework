<?php
declare(strict_types=1);

namespace RouteJet\Database\Migrations;

use RouteJet\Database\Schema\Schema;

abstract class Migration
{
    abstract public function up(Schema $schema): void;
    abstract public function down(Schema $schema): void;
}
