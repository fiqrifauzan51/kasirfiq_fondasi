<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/supabase.php';

date_default_timezone_set('Asia/Jakarta');

$tables = array(
    'users',
    'categories',
    'products',
    'cash_sessions',
    'transactions',
    'transaction_items',
    'expenses',
    'store_settings',
    'sales_targets',
    'product_discounts',
);
$replaceSupabase = in_array('--replace-supabase', $argv, true);
$deleteOrder = array(
    'transaction_items',
    'product_discounts',
    'transactions',
    'cash_sessions',
    'expenses',
    'products',
    'categories',
    'sales_targets',
    'store_settings',
    'users',
);

function mysqlTableExists(PDO $pdo, $table)
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
    );
    $stmt->execute(array($table));
    return (int)$stmt->fetchColumn() > 0;
}

function normalizeMysqlTimestamps(array $row)
{
    foreach (array('created_at', 'updated_at', 'closed_at') as $column) {
        if (!isset($row[$column]) || $row[$column] === '') continue;
        $timestamp = new DateTimeImmutable($row[$column], new DateTimeZone('Asia/Jakarta'));
        $row[$column] = $timestamp->format('Y-m-d\TH:i:sP');
    }

    return $row;
}

try {
    $pdo = getDbConnection();
    $pdo->exec("SET time_zone = '+07:00'");
    $supabase = getSupabaseClient();

    foreach ($tables as $table) {
        if ($table === 'product_discounts' && !mysqlTableExists($pdo, $table)) {
            continue;
        }
        if (!mysqlTableExists($pdo, $table)) {
            throw new RuntimeException(
                'Required MySQL table "' . $table . '" does not exist. No Supabase data was changed.'
            );
        }
        $remote = $supabase->select($table, array('select' => 'id', 'limit' => 1));
        if (!$replaceSupabase && !empty($remote)) {
            throw new RuntimeException(
                'Supabase table "' . $table . '" is not empty. Migration stopped to avoid overwriting data.'
            );
        }
    }

    if ($replaceSupabase) {
        foreach ($deleteOrder as $table) {
            $supabase->delete($table, array('id' => 'not.is.null'), 'return=minimal');
            echo 'Cleared Supabase table ' . $table . '.' . PHP_EOL;
        }
    }

    foreach ($tables as $table) {
        if ($table === 'product_discounts' && !mysqlTableExists($pdo, $table)) {
            echo 'Skipping product_discounts (table not present in MySQL).' . PHP_EOL;
            continue;
        }

        $offset = 0;
        $migrated = 0;
        do {
            $stmt = $pdo->query(
                'SELECT * FROM `' . $table . '` ORDER BY `id` LIMIT 500 OFFSET ' . (int)$offset
            );
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($rows) {
                $rows = array_map('normalizeMysqlTimestamps', $rows);
                $supabase->insert(
                    $table,
                    $rows,
                    array('on_conflict' => 'id'),
                    'resolution=merge-duplicates,return=minimal'
                );
                $count = count($rows);
                $migrated += $count;
                $offset += $count;
            }
        } while (count($rows) === 500);

        echo $table . ': ' . $migrated . ' rows migrated.' . PHP_EOL;
    }

    $supabase->rpc('sync_identity_sequences');

    foreach ($tables as $table) {
        if ($table === 'product_discounts' && !mysqlTableExists($pdo, $table)) {
            continue;
        }
        $localCount = (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
        $remoteCount = 0;
        $offset = 0;
        do {
            $rows = $supabase->select($table, array(
                'select' => 'id',
                'limit' => 500,
                'offset' => $offset,
            ));
            $count = count($rows);
            $remoteCount += $count;
            $offset += $count;
        } while ($count === 500);

        if ($localCount !== $remoteCount) {
            throw new RuntimeException(
                'Verification failed for "' . $table . '": MySQL has ' .
                $localCount . ' rows; Supabase has ' . $remoteCount . '.'
            );
        }
        echo $table . ': verified ' . $remoteCount . ' rows.' . PHP_EOL;
    }

    echo 'Migration completed. MySQL source data was not modified.' . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
