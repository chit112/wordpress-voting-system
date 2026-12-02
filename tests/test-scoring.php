<?php

define('ABSPATH', __DIR__ . '/');
require_once dirname(__DIR__) . '/includes/class-civ-rest.php';

class WP_Error
{
    public $code;

    public function __construct($code, $message, $data)
    {
        $this->code = $code;
    }
}

function __($message, $domain)
{
    return $message;
}

$service = new CIV_REST();
$method = new ReflectionMethod('CIV_REST', 'calculate_ranking');
if (PHP_VERSION_ID < 80100) {
    $method->setAccessible(true);
}

function assert_true($condition, $message)
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function smoothed_win_rate_order($ids, $comparisons)
{
    $wins = array_fill_keys($ids, 0);
    $counts = array_fill_keys($ids, 0);
    foreach ($comparisons as $comparison) {
        $first = (int) $comparison->first_idea_id;
        $second = (int) $comparison->second_idea_id;
        $first_wins = (int) $comparison->first_wins;
        $total = (int) $comparison->total;
        $wins[$first] += $first_wins;
        $wins[$second] += $total - $first_wins;
        $counts[$first] += $total;
        $counts[$second] += $total;
    }
    $scores = array();
    foreach ($ids as $id) {
        $scores[$id] = ($wins[$id] + 1) / ($counts[$id] + 2);
    }
    uksort($scores, function ($first, $second) use ($scores) {
        if ($scores[$first] === $scores[$second]) {
            return $first <=> $second;
        }
        return $scores[$second] <=> $scores[$first];
    });
    return array_keys($scores);
}

$ideas = array(
    (object) array('id' => 1, 'idea_text' => 'Alpha'),
    (object) array('id' => 2, 'idea_text' => 'Beta'),
    (object) array('id' => 3, 'idea_text' => 'Gamma'),
);

$no_votes = $method->invoke($service, $ideas, array());
assert_true(count($no_votes) === 3, 'all active ideas are ranked without votes');
assert_true($no_votes[0]['score'] === 0.5 && $no_votes[1]['score'] === 0.5 && $no_votes[2]['score'] === 0.5, 'no-data ideas receive neutral scores');
assert_true($no_votes[0]['low_data'] === true && $no_votes[0]['comparisons'] === 0, 'no-data ideas are marked uncertain');

$comparisons = array();
$comparisons[] = (object) array('first_idea_id' => 1, 'second_idea_id' => 2, 'first_wins' => 12, 'total' => 12);
$comparisons[] = (object) array('first_idea_id' => 2, 'second_idea_id' => 3, 'first_wins' => 12, 'total' => 12);
$comparisons[] = (object) array('first_idea_id' => 1, 'second_idea_id' => 3, 'first_wins' => 12, 'total' => 12);
$ranking = $method->invoke($service, $ideas, $comparisons);
assert_true(array_column($ranking, 'id') === array(1, 2, 3), 'stronger pairwise results rank in order');
assert_true($ranking[0]['comparisons'] === 24 && $ranking[1]['comparisons'] === 24 && $ranking[2]['comparisons'] === 24, 'comparison counts include both sides of each vote');
assert_true($ranking[0]['low_data'] === false, 'ideas with sufficient comparisons are not flagged low-data');

$tie = array((object) array('first_idea_id' => 1, 'second_idea_id' => 2, 'first_wins' => 4, 'total' => 8));
$two_ideas = array_slice($ideas, 0, 2);
$tied_ranking = $method->invoke($service, $two_ideas, $tie);
assert_true($tied_ranking[0]['score'] === 0.5 && $tied_ranking[1]['score'] === 0.5, 'balanced results remain tied');

$sparse = array(
    (object) array('first_idea_id' => 1, 'second_idea_id' => 2, 'first_wins' => 1, 'total' => 1),
    (object) array('first_idea_id' => 2, 'second_idea_id' => 3, 'first_wins' => 1, 'total' => 1),
);
$sparse_ranking = $method->invoke($service, $ideas, $sparse);
assert_true(array_column($sparse_ranking, 'id') === array(1, 2, 3), 'sparse chain ranking agrees with the smoothed win-rate baseline');
assert_true(array_column($sparse_ranking, 'id') === smoothed_win_rate_order(array(1, 2, 3), $sparse), 'Bradley-Terry and smoothed win-rate baseline agree on the sparse chain fixture');
assert_true($sparse_ranking[0]['low_data'] && $sparse_ranking[1]['low_data'] && $sparse_ranking[2]['low_data'], 'sparse comparisons remain explicitly uncertain');

$high_volume = array((object) array('first_idea_id' => 1, 'second_idea_id' => 2, 'first_wins' => 600, 'total' => 1000));
$high_volume_ranking = $method->invoke($service, $two_ideas, $high_volume);
assert_true(array_column($high_volume_ranking, 'id') === array(1, 2), 'a high-volume majority ranks the winning idea first');
assert_true(abs($high_volume_ranking[0]['score'] - 0.6) < 0.001, 'a high-volume score remains close to its observed win rate');

$reverse_order = array((object) array('first_idea_id' => 2, 'second_idea_id' => 1, 'first_wins' => 400, 'total' => 1000));
$reverse_ranking = $method->invoke($service, $two_ideas, $reverse_order);
assert_true($reverse_ranking === $high_volume_ranking, 'reversing matchup display order does not change results');

$high_volume_tie = array((object) array('first_idea_id' => 1, 'second_idea_id' => 2, 'first_wins' => 5000, 'total' => 10000));
$high_volume_tied_ranking = $method->invoke($service, $two_ideas, $high_volume_tie);
assert_true($high_volume_tied_ranking[0]['score'] === 0.5 && $high_volume_tied_ranking[1]['score'] === 0.5, 'high-volume balanced results remain tied');

$uneven_ideas = array_merge($ideas, array((object) array('id' => 4, 'idea_text' => 'Delta')));
$uneven_comparisons = array(
    (object) array('first_idea_id' => 1, 'second_idea_id' => 2, 'first_wins' => 500000, 'total' => 1000000),
    (object) array('first_idea_id' => 3, 'second_idea_id' => 4, 'first_wins' => 500000, 'total' => 1000000),
    (object) array('first_idea_id' => 2, 'second_idea_id' => 3, 'first_wins' => 1, 'total' => 1),
);
$uneven_ranking = $method->invoke($service, $uneven_ideas, $uneven_comparisons);
assert_true(is_array($uneven_ranking), 'unevenly distributed comparisons converge');
assert_true(in_array($uneven_ranking[0]['id'], array(1, 2), true) && in_array($uneven_ranking[1]['id'], array(1, 2), true), 'the connected winning group ranks above the losing group');
assert_true(abs($uneven_ranking[0]['score'] - 0.7624) < 0.001 && abs($uneven_ranking[3]['score'] - 0.2376) < 0.001, 'weak connections are accounted for even with much larger within-group totals');

$varied_ideas = $uneven_ideas;
$varied_ideas[] = (object) array('id' => 5, 'idea_text' => 'Epsilon');
$varied_ideas[] = (object) array('id' => 6, 'idea_text' => 'Zeta');
$varied_comparisons = array();
foreach (array(
    array(1, 2, 25162, 33639), array(1, 3, 37722, 89938), array(1, 4, 10167, 19199),
    array(1, 5, 42188, 45503), array(1, 6, 6145, 23508), array(2, 3, 6114, 88455),
    array(2, 4, 4569, 11211), array(2, 6, 4412, 17761), array(3, 4, 237, 2727),
    array(3, 6, 5577, 21790), array(4, 5, 12331, 20285), array(4, 6, 60548, 75558),
) as $game) {
    $varied_comparisons[] = (object) array('first_idea_id' => $game[0], 'second_idea_id' => $game[1], 'first_wins' => $game[2], 'total' => $game[3]);
}
$varied_ranking = $method->invoke($service, $varied_ideas, $varied_comparisons);
assert_true(is_array($varied_ranking) && count($varied_ranking) === 6, 'large varied comparisons converge despite floating-point precision');

echo "Scoring fixtures passed.\n";
