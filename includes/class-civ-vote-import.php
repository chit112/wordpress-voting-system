<?php

if (!defined('ABSPATH')) {
    exit;
}

final class CIV_Vote_Import
{
    private static function error($message)
    {
        return new WP_Error('civ_vote_import', $message);
    }

    private static function csv_rows($path, $required, $limit)
    {
        $file = fopen($path, 'r');
        if (!$file) {
            return self::error(__('The CSV could not be read.', 'community-idea-voting'));
        }
        $headers = fgetcsv($file, 0, ',', '"', '');
        if ($headers && isset($headers[0])) {
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
        }
        if (!$headers || count($headers) !== count(array_unique($headers)) || array_diff($required, $headers)) {
            fclose($file);
            return self::error(__('CSV headers do not match the source export.', 'community-idea-voting'));
        }
        $positions = array_flip($headers);
        $rows = array();
        while (($values = fgetcsv($file, 0, ',', '"', '')) !== false) {
            if ($values === array(null)) {
                continue;
            }
            if (count($values) !== count($headers) || count($rows) >= $limit) {
                fclose($file);
                return self::error(__('The CSV has an incomplete row or too many rows.', 'community-idea-voting'));
            }
            $row = array();
            foreach ($required as $name) {
                $row[$name] = trim((string) $values[$positions[$name]]);
            }
            $rows[] = $row;
        }
        fclose($file);
        return $rows;
    }

    public static function parse($choices_path, $votes_path)
    {
        $choices = self::csv_rows($choices_path, array('Id', 'Question Id', 'Wins', 'Losses', 'Votes', 'Data', 'Seed'), 5000);
        if (is_wp_error($choices)) {
            return $choices;
        }
        $votes = self::csv_rows($votes_path, array('Id', 'Question Id', 'Choice Id', 'Loser Choice Id', 'Created At'), 100000);
        if (is_wp_error($votes)) {
            return $votes;
        }
        $ideas = array();
        $question = null;
        $active = 0;
        foreach ($choices as $row) {
            $id = $row['Id'];
            $text = sanitize_textarea_field($row['Data']);
            $length = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
            if (!ctype_digit($id) || $id === '0' || isset($ideas[$id]) || !ctype_digit($row['Question Id']) ||
                ($question !== null && $question !== $row['Question Id']) ||
                !in_array($row['Seed'], array('Seed', 'User'), true) || $text === '' || $length > 1000 ||
                !ctype_digit($row['Wins']) || !ctype_digit($row['Losses']) || !ctype_digit($row['Votes'])) {
                return self::error(__('Invalid choice data; no import was saved.', 'community-idea-voting'));
            }
            $question = $row['Question Id'];
            $status = $row['Seed'] === 'Seed' ? 'active' : 'pending';
            $active += $status === 'active' ? 1 : 0;
            $ideas[$id] = array('text' => $text, 'status' => $status, 'wins' => 0, 'losses' => 0, 'expected' => $row);
        }
        if ($active < 2) {
            return self::error(__('The export must contain at least two seed ideas.', 'community-idea-voting'));
        }
        $seen = array();
        $comparisons = array();
        foreach ($votes as $row) {
            $id = $row['Id'];
            $winner = $row['Choice Id'];
            $loser = $row['Loser Choice Id'];
            if (!ctype_digit($id) || $id === '0' || isset($seen[$id]) || $row['Question Id'] !== $question ||
                !isset($ideas[$winner], $ideas[$loser]) || $winner === $loser ||
                !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/', $row['Created At'])) {
                return self::error(__('Invalid or duplicate vote data; no import was saved.', 'community-idea-voting'));
            }
            try {
                $date = new DateTimeImmutable($row['Created At'], new DateTimeZone('UTC'));
            } catch (Exception $exception) {
                return self::error(__('Invalid vote timestamp; no import was saved.', 'community-idea-voting'));
            }
            if ($date->format('Y-m-d\TH:i:s') !== substr($row['Created At'], 0, 19)) {
                return self::error(__('Invalid vote timestamp; no import was saved.', 'community-idea-voting'));
            }
            $seen[$id] = true;
            $ideas[$winner]['wins']++;
            $ideas[$loser]['losses']++;
            $comparisons[] = array('id' => $id, 'winner' => $winner, 'loser' => $loser, 'time' => $date->format('Y-m-d H:i:s'));
        }
        foreach ($ideas as $idea) {
            if ((int) $idea['expected']['Wins'] !== $idea['wins'] ||
                (int) $idea['expected']['Losses'] !== $idea['losses'] ||
                (int) $idea['expected']['Votes'] !== $idea['wins'] + $idea['losses']) {
                return self::error(__('The vote totals do not match the Choices export. Export both sheets from the same complete workbook.', 'community-idea-voting'));
            }
        }
        return array('ideas' => $ideas, 'votes' => $comparisons);
    }

    public static function save($survey_id, $data)
    {
        global $wpdb;
        $surveys = CIV_DB::table('surveys');
        $ideas = CIV_DB::table('ideas');
        $matchups = CIV_DB::table('matchups');
        if ($wpdb->query('START TRANSACTION') === false) {
            return self::error(__('The import transaction could not start.', 'community-idea-voting'));
        }
        $survey = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$surveys} WHERE id = %d FOR UPDATE", $survey_id));
        $idea_count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$ideas} WHERE survey_id = %d", $survey_id));
        $vote_count = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$matchups} WHERE survey_id = %d", $survey_id));
        if (!$survey || $survey->kind !== 'live' || $survey->status !== 'open' || $idea_count === null || $vote_count === null ||
            (int) $idea_count !== 0 || (int) $vote_count !== 0) {
            $wpdb->query('ROLLBACK');
            return self::error(__('Choose an empty open survey. No import was saved.', 'community-idea-voting'));
        }
        $ids = array();
        foreach ($data['ideas'] as $source_id => $idea) {
            $ids[$source_id] = CIV_DB::add_idea($survey_id, $idea['text'], $idea['status']);
            if (!$ids[$source_id]) {
                $wpdb->query('ROLLBACK');
                return self::error(__('An idea could not be saved; no import was saved.', 'community-idea-voting'));
            }
        }
        foreach (array_chunk($data['votes'], 200) as $batch) {
            $placeholders = array();
            $values = array();
            foreach ($batch as $vote) {
                $placeholders[] = '(%d,%d,%d,%s,%s,%s,%d,%s,%s)';
                array_push($values, $survey_id, $ids[$vote['winner']], $ids[$vote['loser']],
                    hash('sha256', 'civ-import:' . $survey_id . ':' . $vote['id']),
                    hash('sha256', 'civ-import-session'), 'vote', $ids[$vote['winner']], $vote['time'], $vote['time']);
            }
            $sql = "INSERT INTO {$matchups} (survey_id,first_idea_id,second_idea_id,token_hash,session_hash,response_kind,winner_idea_id,issued_at,responded_at) VALUES " . implode(',', $placeholders);
            if ($wpdb->query($wpdb->prepare($sql, $values)) !== count($batch)) {
                $wpdb->query('ROLLBACK');
                return self::error(__('Votes could not be saved; no import was saved.', 'community-idea-voting'));
            }
        }
        if (!CIV_DB::audit($survey_id, 0, 'votes_imported', '', '', 'Imported ' . count($data['ideas']) . ' ideas and ' . count($data['votes']) . ' comparisons.')) {
            $wpdb->query('ROLLBACK');
            return self::error(__('Import history could not be saved; no import was saved.', 'community-idea-voting'));
        }
        if ($wpdb->query('COMMIT') === false) {
            return self::error(__('The import could not be confirmed. Check the survey before retrying.', 'community-idea-voting'));
        }
        return true;
    }
}
