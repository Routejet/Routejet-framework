<?php
declare(strict_types=1);

namespace RouteJet\Database\Migrations;

final class MigrationCreator
{
    public function create(string $directory, string $name, ?string $table = null): string
    {
        if (strlen($name) > 100 || !preg_match('/^[a-z][a-z0-9_]*$/D', $name)) {
            throw new \InvalidArgumentException('Migration names must use lowercase letters, numbers, and underscores.');
        }
        if ($table === null && preg_match('/^create_([a-z][a-z0-9_]*)_table$/D', $name, $matches)) {
            $table = $matches[1];
        }
        if ($table !== null && (strlen($table) > 64 || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table))) {
            throw new \InvalidArgumentException('Invalid migration table name.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create migrations directory.');
        }
        foreach (glob($directory . '/*_' . $name . '.php') ?: [] as $existing) {
            throw new \LogicException('A migration with this name already exists.');
        }
        $timestamp = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y_m_d_His_u');
        $path = $directory . '/' . $timestamp . '_' . $name . '.php';
        $up = $table === null ? '        // Apply your schema changes here.'
            : "        \$schema->create('{$table}', static function (Blueprint \$table): void {\n            \$table->id();\n            // Add your columns here.\n            \$table->timestamps();\n        });";
        $down = $table === null ? '        // Reverse your schema changes here.' : "        \$schema->dropIfExists('{$table}');";
        $contents = "<?php\ndeclare(strict_types=1);\n\nuse RouteJet\\Database\\Migrations\\Migration;\nuse RouteJet\\Database\\Schema\\Blueprint;\nuse RouteJet\\Database\\Schema\\Schema;\n\nreturn new class extends Migration {\n    public function up(Schema \$schema): void\n    {\n{$up}\n    }\n\n    public function down(Schema \$schema): void\n    {\n{$down}\n    }\n};\n";
        $file = fopen($path, 'x');
        if ($file === false) {
            throw new \RuntimeException('Cannot create migration file.');
        }
        try {
            if (fwrite($file, $contents) !== strlen($contents)) {
                throw new \RuntimeException('Cannot write complete migration file.');
            }
        } catch (\Throwable $exception) {
            fclose($file);
            unlink($path);
            throw $exception;
        }
        fclose($file);
        return $path;
    }
}
