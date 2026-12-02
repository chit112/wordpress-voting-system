<?php

define('ABSPATH', __DIR__ . '/');
require_once dirname(__DIR__) . '/includes/class-civ-db.php';

function current_time($type, $gmt)
{
    return '2026-01-02 03:04:05';
}

class Import_Test_DB
{
    public $prefix = 'wp_';
    public $table;
    public $row;
    public $fail = false;

    public function insert($table, $data, $formats)
    {
        $this->table = $table;
        $this->row = array();
        $original_formats = $formats;
        foreach ($data as $key => $value) {
            $format = array_shift($formats);
            if (!$format) {
                $format = reset($original_formats);
            }
            $this->row[$key] = $value === null ? null : sprintf($format, $value);
        }
        return $this->fail ? false : 1;
    }
}

function assert_import($condition, $message)
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$wpdb = new Import_Test_DB();
$row = array(
    'idea' => 'A better idea',
    'idea_status' => 'approved',
    'score' => '0.72',
    'comparison_count' => '14',
    'source' => 'Legacy export',
    'source_timestamp' => '2025-02-10 12:30:00',
);
assert_import(CIV_DB::add_historical_result(7, $row), 'historical result is inserted');
assert_import($wpdb->table === 'wp_civ_historical_results', 'historical results use the prefixed table');
assert_import($wpdb->row['survey_id'] === '7' && $wpdb->row['idea_text'] === 'A better idea', 'survey and idea are preserved');
assert_import($wpdb->row['idea_status'] === 'active', 'approved ideas remain visible');
assert_import((float) $wpdb->row['score'] === 0.72 && (int) $wpdb->row['comparison_count'] === 14, 'score and comparison count are preserved');
assert_import($wpdb->row['source'] === 'Legacy export' && $wpdb->row['source_timestamp'] === '2025-02-10 12:30:00', 'source metadata is preserved');
assert_import($wpdb->row['imported_at'] === '2026-01-02 03:04:05', 'import timestamp is preserved');

$row['idea_status'] = 'pending';
$row['score'] = '';
$row['comparison_count'] = '';
$row['source'] = '';
$row['source_timestamp'] = null;
assert_import(CIV_DB::add_historical_result(7, $row), 'a result with optional fields omitted is inserted');
assert_import($wpdb->row['idea_status'] === 'pending' && $wpdb->row['score'] === null, 'pending status and missing score are preserved');
assert_import((int) $wpdb->row['comparison_count'] === 0 && $wpdb->row['source'] === 'legacy survey export' && $wpdb->row['source_timestamp'] === null, 'optional metadata uses documented defaults');

$wpdb->fail = true;
assert_import(!CIV_DB::add_historical_result(7, $row), 'database failures are reported');

echo "Import fixtures passed.\n";
