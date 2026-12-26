<?php

namespace App\Plugins\User\Yuyuquizzes\Services;

class QuizResponseEvaluation
{
    public static function responses($revision)
    {
        switch ($revision->question_type) {
            case 'single_choice':
                return $revision->choices;
            case 'word':
            case 'multiple_word':
                return $revision->correct_answers;
            default:
                return collect();
        }
    }

    public static function hasPoints($revision): bool
    {
        $responses = self::responses($revision);

        return $responses->isNotEmpty() && $responses->every(
            fn ($response) => $response->response_points !== null
        );
    }

    public static function maxPoints($revision, bool $use_response_points): float
    {
        if (!$use_response_points || !self::hasPoints($revision)) {
            return (float) $revision->points;
        }

        $responses = self::responses($revision);
        if ($revision->question_type === 'multiple_word') {
            return round($responses->groupBy('answer_group')->sum(
                fn ($group) => (float) $group->max('response_points')
            ), 2);
        }

        return (float) $responses->max('response_points');
    }


    public static function matchMultipleWord($revision, array $inputs): array
    {
        $groups = $revision->correct_answers->groupBy('answer_group')->sortKeys()->values()->all();
        $options = $revision->normalization_options;
        $texts = array_map(
            fn ($input) => self::normalizeText($input, $options),
            array_slice(array_values($inputs), 0, count($groups))
        );

        $candidates = [];
        foreach ($groups as $groupIndex => $responses) {
            foreach ($responses as $response) {
                $text = self::normalizeText($response->answer_text, $options);
                $previous = $candidates[$groupIndex][$text] ?? null;
                if ($text !== '' && ($previous === null || (float) $response->response_points > (float) $previous->response_points)) {
                    $candidates[$groupIndex][$text] = $response;
                }
            }
        }

        if ($revision->answer_order_fixed) {
            $matches = [];
            foreach ($texts as $index => $text) {
                if (isset($candidates[$index][$text])) {
                    $matches[] = $candidates[$index][$text];
                }
            }

            return $matches;
        }

        // 入力順に依存しない並びで、回答とグループを一対一に対応付ける。
        $texts = array_values(array_filter($texts, fn ($text) => $text !== ''));
        sort($texts, SORT_STRING);
        $groupCount = count($groups);
        $weights = [];
        foreach ($texts as $text) {
            $row = [];
            for ($groupIndex = 0; $groupIndex < $groupCount; $groupIndex++) {
                $candidate = $candidates[$groupIndex][$text] ?? null;
                // 1点を100に換算。合計点が同じ場合は一致件数を優先する。
                $row[] = $candidate === null
                    ? 0
                    : (int) round((float) $candidate->response_points * 100) * ($groupCount + 1) + 1;
            }
            $weights[] = $row;
        }

        $matches = [];
        foreach (self::maximumWeightAssignment($weights, $groupCount) as $groupIndex => $responseIndex) {
            $candidate = $candidates[$groupIndex][$texts[$responseIndex]] ?? null;
            if ($candidate !== null) {
                $matches[] = $candidate;
            }
        }

        return $matches;
    }

    /**
     * ハンガリアン法で合計重みを最大化する。各行・列を最大1回使う。
     * 行は正規化済みの回答順、列はグループ番号順。探索もこの順で行う。
     */
    private static function maximumWeightAssignment(array $weights, int $columnCount): array
    {
        $rowCount = count($weights);
        $rowPotential = array_fill(0, $rowCount + 1, 0);
        $columnPotential = array_fill(0, $columnCount + 1, 0);
        $rowByColumn = array_fill(0, $columnCount + 1, 0);
        $previousColumn = array_fill(0, $columnCount + 1, 0);

        for ($row = 1; $row <= $rowCount; $row++) {
            $rowByColumn[0] = $row;
            $column = 0;
            $visited = array_fill(0, $columnCount + 1, false);
            $distance = array_fill(0, $columnCount + 1, PHP_INT_MAX);
            do {
                $visited[$column] = true;
                $currentRow = $rowByColumn[$column];
                $delta = PHP_INT_MAX;
                $nextColumn = 0;
                for ($candidate = 1; $candidate <= $columnCount; $candidate++) {
                    if ($visited[$candidate]) {
                        continue;
                    }
                    $cost = -$weights[$currentRow - 1][$candidate - 1]
                        - $rowPotential[$currentRow] - $columnPotential[$candidate];
                    if ($cost < $distance[$candidate]) {
                        $distance[$candidate] = $cost;
                        $previousColumn[$candidate] = $column;
                    }
                    if ($distance[$candidate] < $delta) {
                        $delta = $distance[$candidate];
                        $nextColumn = $candidate;
                    }
                }

                for ($candidate = 0; $candidate <= $columnCount; $candidate++) {
                    if ($visited[$candidate]) {
                        $rowPotential[$rowByColumn[$candidate]] += $delta;
                        $columnPotential[$candidate] -= $delta;
                    } else {
                        $distance[$candidate] -= $delta;
                    }
                }
                $column = $nextColumn;
            } while ($rowByColumn[$column] !== 0);

            do {
                $previous = $previousColumn[$column];
                $rowByColumn[$column] = $rowByColumn[$previous];
                $column = $previous;
            } while ($column !== 0);
        }

        $assignment = [];
        for ($column = 1; $column <= $columnCount; $column++) {
            if ($rowByColumn[$column] !== 0) {
                $assignment[$column - 1] = $rowByColumn[$column] - 1;
            }
        }

        return $assignment;
    }

    public static function parseRules(?string $input): array
    {
        $rules = [];
        $seen = [];
        foreach (preg_split('/\R/u', trim((string) $input)) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (!preg_match('/^\s*(\d{1,6}(?:\.\d{1,2})?)\s*[:：]\s*(\S.*)$/u', $line, $matches)) {
                throw new \InvalidArgumentException('所見は1行に1件、「下限点: 所見」の形式で入力してください。');
            }
            $minimum = (float) $matches[1];
            $key = number_format($minimum, 2, '.', '');
            if (isset($seen[$key])) {
                throw new \InvalidArgumentException('同じ下限点を複数回設定できません。');
            }
            $seen[$key] = true;
            $rules[] = ['minimum' => $minimum, 'text' => trim($matches[2])];
        }
        usort($rules, fn ($a, $b) => $b['minimum'] <=> $a['minimum']);

        return $rules;
    }

    public static function rulesText(?array $rules): string
    {
        return implode("\n", array_map(
            fn ($rule) => $rule['minimum'] . ': ' . $rule['text'],
            $rules ?? []
        ));
    }

    public static function ruleValidation(): array
    {
        return ['nullable', 'string', 'max:12000', function ($attribute, $value, $fail) {
            try {
                self::parseRules($value);
            } catch (\InvalidArgumentException $exception) {
                $fail($exception->getMessage());
            }
        }];
    }

    public static function feedbackForScore(array $rules, float $score): ?string
    {
        foreach ($rules as $rule) {
            if ($score >= $rule['minimum']) {
                return $rule['text'];
            }
        }

        return null;
    }

    public static function forAttempt($attempt, array $category_results): array
    {
        $snapshot = $attempt->feedback_snapshot;
        if ($snapshot === null || $attempt->grading_status !== 'graded') {
            return [];
        }

        $parts = [];
        $overall = self::feedbackForScore($snapshot['overall'], (float) $attempt->total_score);
        if ($overall !== null) {
            $parts[] = ['label' => null, 'text' => $overall];
        }
        foreach ($category_results as $group) {
            foreach ($group['categories'] as $category) {
                $rules = $snapshot['categories'][$category['id']] ?? [];
                $text = self::feedbackForScore($rules, $category['earned_score']);
                if ($text !== null && $category['question_count'] > 0) {
                    $parts[] = ['label' => $category['name'], 'text' => $text];
                }
            }
        }

        $submission = app(QuizSubmissionService::class);
        foreach ($attempt->attempt_pages as $page) {
            foreach ($page->attempt_questions as $question) {
                $responses = $submission->matchedResponses($question, $question->answer, (bool) $attempt->use_response_points);
                $texts = [];
                foreach ($responses as $response) {
                    $text = trim($response->response_feedback ?? '');
                    if ($text !== '') {
                        $texts[] = $text;
                    }
                }
                if ($texts !== []) {
                    $parts[] = [
                        'label' => sprintf('ページ%dの設問%d', $page->display_sequence, $question->display_sequence),
                        'text' => implode(' ', $texts),
                    ];
                }
            }
        }

        return $parts;
    }

    public static function normalizeText($text, $options)
    {
        $options = is_array($options) ? $options : [];
        $text = (string)$text;

        if (!array_key_exists('trim', $options) || !empty($options['trim'])) {
            $text = trim($text);
        }

        if (!empty($options['normalize_width']) && function_exists('mb_convert_kana')) {
            $text = mb_convert_kana($text, 'asKV', 'UTF-8');
        }

        if (!empty($options['collapse_spaces'])) {
            $text = preg_replace('/[\s　]+/u', ' ', $text);
        }

        if (!empty($options['ignore_spaces'])) {
            $text = preg_replace('/[\s　]+/u', '', $text);
        }

        if (!empty($options['ignore_case']) && function_exists('mb_strtolower')) {
            $text = mb_strtolower($text, 'UTF-8');
        }

        return $text;
    }
}
