<?php
declare(strict_types=1);

use RouteJet\Database\Migrations\Migration;
use RouteJet\Database\Schema\Blueprint;
use RouteJet\Database\Schema\Schema;

return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamps();
        });
    }

    public function down(Schema $schema): void
    {
        $schema->dropIfExists('users');
    }
};
