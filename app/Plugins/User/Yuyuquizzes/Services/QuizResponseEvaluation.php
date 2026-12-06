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
        return $use_response_points && self::hasPoints($revision)
            ? (float) self::responses($revision)->max('response_points')
            : (float) $revision->points;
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
                $response = $submission->matchedResponse($question, $question->answer);
                $text = $response->response_feedback ?? '';
                if (trim($text) !== '') {
                    $parts[] = [
                        'label' => sprintf('ページ%dの設問%d', $page->display_sequence, $question->display_sequence),
                        'text' => $text,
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
