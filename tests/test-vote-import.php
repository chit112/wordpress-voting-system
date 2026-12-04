<?php

define('ABSPATH', __DIR__ . '/');
require_once dirname(__DIR__) . '/includes/class-civ-db.php';
require_once dirname(__DIR__) . '/includes/class-civ-vote-import.php';
require_once dirname(__DIR__) . '/includes/class-civ-rest.php';

class WP_Error
{
    public $message;
    public function __construct($code, $message) { $this->message = $message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function __($message, $domain) { return $message; }
function sanitize_textarea_field($text) { return trim($text); }
function sanitize_key($text) { return $text; }
function current_time($type, $gmt) { return '2026-01-02 03:04:05'; }
function get_current_user_id() { return 1; }

class Vote_Import_Test_DB
{
    public $prefix = 'wp_';
    public $insert_id = 0;
    public $queries = array();
    public $rows = array();
    public $fail_votes = false;
    public $existing = 0;
    public function prepare($sql, ...$args) { return $sql; }
    public function get_row($sql) { return (object) array('kind' => 'live', 'status' => 'open'); }
    public function get_var($sql) { return $this->existing; }
    public function insert($table, $data, $formats) {
        $this->rows[] = array($table, $data);
        $this->insert_id++;
        return 1;
    }
    public function query($sql) {
        $this->queries[] = $sql;
        if (strpos($sql, 'INSERT INTO') === 0) {
            return $this->fail_votes ? false : substr_count($sql, '(%d,%d,%d,%s,%s,%s,%d,%s,%s)');
        }
        return 1;
    }
}
function check_vote_import($condition, $message)
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}
function csv_file($rows)
{
    $file = fopen('php://temp', 'w+');
    foreach ($rows as $row) {
        fputcsv($file, $row, ',', '"', '');
    }
    rewind($file);
    $path = 'data://text/plain;base64,' . base64_encode(stream_get_contents($file));
    fclose($file);
    return $path;
}

$choice_rows = array(
    array('Id', 'Question Id', 'Wins', 'Losses', 'Votes', 'Data', 'Seed'),
    array('10', '7', '1', '0', '1', 'First', 'Seed'),
    array('11', '7', '0', '1', '1', 'Second', 'Seed'),
    array('12', '7', '0', '0', '0', 'Suggestion', 'User'),
);
$vote_rows = array(
    array('Id', 'Question Id', 'Choice Id', 'Loser Choice Id', 'Created At'),
    array('20', '7', '10', '11', '2024-11-14T20:28:44.735Z'),
);
$choices = csv_file($choice_rows);
$votes = csv_file($vote_rows);
$choices_path = $choices;
$votes_path = $votes;
$data = CIV_Vote_Import::parse($choices_path, $votes_path);
check_vote_import(!is_wp_error($data), 'valid exports parse');
check_vote_import($data['ideas'][12]['status'] === 'pending', 'user submissions stay pending');
check_vote_import($data['votes'][0]['time'] === '2024-11-14 20:28:44', 'timestamps stay in UTC');

$wpdb = new Vote_Import_Test_DB();
check_vote_import(CIV_Vote_Import::save(1, $data) === true, 'valid import commits');
check_vote_import(in_array('COMMIT', $wpdb->queries, true), 'transaction is committed');
check_vote_import($wpdb->rows[0][1]['status'] === 'active' && $wpdb->rows[2][1]['status'] === 'pending', 'idea statuses are saved');

$wpdb = new Vote_Import_Test_DB();
$wpdb->fail_votes = true;
check_vote_import(is_wp_error(CIV_Vote_Import::save(1, $data)), 'storage error is reported');
check_vote_import(in_array('ROLLBACK', $wpdb->queries, true) && !in_array('COMMIT', $wpdb->queries, true), 'storage error rolls back');
$wpdb = new Vote_Import_Test_DB();
$wpdb->existing = 1;
check_vote_import(is_wp_error(CIV_Vote_Import::save(1, $data)), 'nonempty survey is rejected');

$duplicate = csv_file(array_merge($vote_rows, array($vote_rows[1])));
check_vote_import(is_wp_error(CIV_Vote_Import::parse($choices_path, $duplicate)), 'duplicate votes rejected');
$missing = csv_file(array($vote_rows[0]));
check_vote_import(is_wp_error(CIV_Vote_Import::parse($choices_path, $missing)), 'incomplete vote export rejected');
$invalid = $vote_rows;
$invalid[1][3] = '99';
$unknown = csv_file($invalid);
check_vote_import(is_wp_error(CIV_Vote_Import::parse($choices_path, $unknown)), 'unknown ideas rejected');

if (isset($argv[1], $argv[2])) {
    $actual = CIV_Vote_Import::parse($argv[1], $argv[2]);
    check_vote_import(!is_wp_error($actual), is_wp_error($actual) ? $actual->message : 'workbook parses');
    $wpdb = new Vote_Import_Test_DB();
    check_vote_import(CIV_Vote_Import::save(1, $actual) === true, 'complete workbook saves in batches');
    $inserts = array_filter($wpdb->queries, function ($query) { return strpos($query, 'INSERT INTO') === 0; });
    check_vote_import(count($inserts) === (int) ceil(count($actual['votes']) / 200), 'all workbook votes are batched');
    $ranking_ideas = array();
    foreach ($actual['ideas'] as $id => $idea) {
        if ($idea['status'] === 'active') {
            $ranking_ideas[] = (object) array('id' => $id, 'idea_text' => $idea['text']);
        }
    }
    $groups = array();
    foreach ($actual['votes'] as $vote) {
        $key = $vote['winner'] . ':' . $vote['loser'];
        if (!isset($groups[$key])) {
            $groups[$key] = (object) array('first_idea_id' => $vote['winner'], 'second_idea_id' => $vote['loser'], 'first_wins' => 0, 'total' => 0);
        }
        $groups[$key]->first_wins++;
        $groups[$key]->total++;
    }
    $ranking = new ReflectionMethod('CIV_REST', 'calculate_ranking');
    $ranking->setAccessible(true);
    $result = $ranking->invoke(new CIV_REST(), $ranking_ideas, array_values($groups));
    check_vote_import(is_array($result) && count($result) === count($ranking_ideas), 'imported votes produce a live ranking');
    $first = $ranking_ideas[0]->id;
    $second = $ranking_ideas[1]->id;
    $key = $first . ':' . $second;
    if (!isset($groups[$key])) {
        $groups[$key] = (object) array('first_idea_id' => $first, 'second_idea_id' => $second, 'first_wins' => 0, 'total' => 0);
    }
    $groups[$key]->first_wins++;
    $groups[$key]->total++;
    $updated = $ranking->invoke(new CIV_REST(), $ranking_ideas, array_values($groups));
    check_vote_import(is_array($updated), 'ranking accepts subsequent live votes');
    check_vote_import(array_sum(array_column($updated, 'comparisons')) === array_sum(array_column($result, 'comparisons')) + 2, 'new vote adds a comparison to both ideas');
    echo count($actual['ideas']) . ' ideas and ' . count($actual['votes']) . " votes validated.\n";
}
echo "Vote import fixtures passed.\n";
