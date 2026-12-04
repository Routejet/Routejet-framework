<?php
declare(strict_types=1);

use RouteJet\Database\Migrations\Migration;
use RouteJet\Database\Schema\Blueprint;
use RouteJet\Database\Schema\Schema;

return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->table('users', static function (Blueprint $table): void {
            $table->string('password_hash', 255)->nullable();
        });

        $schema->create('refresh_tokens', static function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('user_id')->index();
            $table->string('token_hash', 64)->unique();
            $table->bigInteger('expires_at');
            $table->bigInteger('revoked_at')->nullable();
            $table->bigInteger('created_at');
        });

        $schema->create('auth_attempts', static function (Blueprint $table): void {
            $table->id();
            $table->string('key_hash', 64)->unique();
            $table->integer('attempts');
            $table->bigInteger('window_start')->index();
        });
    }

    public function down(Schema $schema): void
    {
        $schema->dropIfExists('auth_attempts');
        $schema->dropIfExists('refresh_tokens');
        $schema->dropColumn('users', 'password_hash');
    }
};
