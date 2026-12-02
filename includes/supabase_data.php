<?php

require_once __DIR__ . '/../config/supabase.php';

date_default_timezone_set('Asia/Jakarta');

function supabase_timestamp_range($column, $fromDate, $toDate)
{
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column)) {
        throw new InvalidArgumentException('Invalid Supabase timestamp column.');
    }

    $timezone = new DateTimeZone('Asia/Jakarta');
    $start = (new DateTimeImmutable($fromDate, $timezone))
        ->setTime(0, 0)
        ->format('Y-m-d\TH:i:sP');
    $end = (new DateTimeImmutable($toDate, $timezone))
        ->modify('+1 day')
        ->setTime(0, 0)
        ->format('Y-m-d\TH:i:sP');

    return array(
        'and' => '(' . $column . '.gte.' . $start . ',' . $column . '.lt.' . $end . ')',
    );
}

function supabase_rows($client, $table, array $query = array())
{
    $rows = array();
    $offset = 0;
    $pageSize = 500;
    unset($query['limit'], $query['offset']);

    do {
        $pageQuery = $query;
        $pageQuery['limit'] = $pageSize;
        $pageQuery['offset'] = $offset;
        $page = $client->select($table, $pageQuery);
        if (!is_array($page)) {
            throw new RuntimeException('Unexpected Supabase response for table ' . $table . '.');
        }
        $count = count($page);
        $rows = array_merge($rows, $page);
        $offset += $count;
    } while ($count === $pageSize);

    return $rows;
}

function supabase_first($client, $table, array $query = array())
{
    $query['limit'] = 1;
    $rows = $client->select($table, $query);
    return isset($rows[0]) ? $rows[0] : null;
}

function supabase_insert_one($client, $table, array $row)
{
    $rows = $client->insert($table, array($row));
    if (!isset($rows[0]) || !is_array($rows[0])) {
        throw new RuntimeException('Supabase did not return the inserted ' . $table . ' row.');
    }

    return $rows[0];
}

function supabase_upsert_one($client, $table, array $row, $conflictColumn)
{
    $rows = $client->insert(
        $table,
        array($row),
        array('on_conflict' => $conflictColumn),
        'resolution=merge-duplicates,return=representation'
    );
    if (!isset($rows[0]) || !is_array($rows[0])) {
        throw new RuntimeException('Supabase did not return the saved ' . $table . ' row.');
    }

    return $rows[0];
}

function supabase_update_one($client, $table, array $filters, array $values)
{
    $rows = $client->update($table, $filters, $values);
    if (!isset($rows[0]) || !is_array($rows[0])) {
        throw new RuntimeException('Supabase did not update a row in ' . $table . '.');
    }

    return $rows[0];
}
