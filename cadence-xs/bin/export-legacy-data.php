<?php

declare(strict_types=1);

use Bvlion\CadenceXs\Database\ConnectionFactory;
use Bvlion\CadenceXs\Migration\LegacyDatabaseEnvironmentLoader;
use Bvlion\CadenceXs\Migration\LegacyJsonFileWriter;

require_once __DIR__ . '/../vendor/autoload.php';
$logger = require __DIR__ . '/../bootstrap/logging.php';

const LEGACY_EXPORT_QUERIES = [
    'dating' => <<<'SQL'
        SELECT
            pk AS id,
            target_date,
            message
        FROM dating
        ORDER BY pk
        SQL,
    'mail_api' => <<<'SQL'
        SELECT
            pk AS id,
            target_from,
            to_folder,
            channel,
            user_name,
            icon_url,
            prefix_format,
            enable_flag
        FROM mail_api
        ORDER BY pk
        SQL,
];

$options = getopt('', ['env-file:', 'table:', 'output:']);
$envFile = $options['env-file'] ?? null;
$table = $options['table'] ?? null;
$outputPath = $options['output'] ?? null;

if (
    !is_string($envFile)
    || !is_string($table)
    || !is_string($outputPath)
    || !array_key_exists($table, LEGACY_EXPORT_QUERIES)
) {
    fwrite(
        STDERR,
        "Usage: export-legacy-data.php --env-file=<path> "
            . "--table=<dating|mail_api> --output=<path>\n",
    );
    exit(1);
}

try {
    $legacyDatabase = (new LegacyDatabaseEnvironmentLoader())->load($envFile);
} catch (Throwable $exception) {
    $logger->error('Legacy database settings could not be loaded.', ['exception' => $exception]);
    exit(1);
}

try {
    $connection = (new ConnectionFactory(
        $legacyDatabase['host'],
        $legacyDatabase['port'],
        $legacyDatabase['name'],
        $legacyDatabase['user'],
        $legacyDatabase['password'],
    ))->create();

    $rows = $connection
        ->query(LEGACY_EXPORT_QUERIES[$table])
        ->fetchAll(PDO::FETCH_ASSOC);
    $rowCount = (new LegacyJsonFileWriter())->write($rows, $outputPath);
} catch (Throwable $exception) {
    $logger->error('Legacy export failed.', ['table' => $table, 'exception' => $exception]);
    exit(1);
}

fwrite(STDOUT, sprintf(
    "Exported %d row(s) for %s to %s\n",
    $rowCount,
    $table,
    $outputPath,
));
