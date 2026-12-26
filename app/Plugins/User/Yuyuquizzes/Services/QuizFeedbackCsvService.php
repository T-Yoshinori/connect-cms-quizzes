<?php

namespace App\Plugins\User\Yuyuquizzes\Services;

use App\Models\User\YuyuQuizzes\YuyuQuiz;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuizFeedbackCsvService
{
    private const HEADER = ['対象ID', '照合キー', '対象', '回答別配点', '下限点', '所見', '操作'];

    public function download(int $quizId)
    {
        $quiz = YuyuQuiz::findOrFail($quizId);
        $targets = $this->targets($quiz);

        return response()->streamDownload(function () use ($targets) {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, self::HEADER, ',', '"', '');
            foreach ($targets as $id => $target) {
                foreach ($target['values'] ?: ['0.00' => ''] as $minimum => $feedback) {
                    fputcsv($output, [
                        $id, $target['key'], $this->escapeCell($target['label']),
                        $target['points'], $minimum, $this->escapeCell($feedback), '',
                    ], ',', '"', '');
                }
            }
            fclose($output);
        }, "quiz-{$quizId}-feedback.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function read(string $path): array
    {
        $input = fopen($path, 'rb');
        if ($input === false) {
            $this->fail('CSVを読み込めませんでした。');
        }
        try {
            $header = fgetcsv($input, 0, ',', '"', '');
            if ($header) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
            }
            if ($header !== self::HEADER) {
                $this->fail('ダウンロードした書式を使い、UTF-8のCSVとして保存してください。');
            }
            $rows = [];
            while (($cells = fgetcsv($input, 0, ',', '"', '')) !== false) {
                $line = count($rows) + 2;
                if ($line > 20001) {
                    $this->fail('CSVのデータは20,000行までです。');
                }
                if ($cells === [null]) {
                    $rows[] = [];
                    continue;
                }
                if (count($cells) !== count(self::HEADER)
                    || !mb_check_encoding(implode('', $cells), 'UTF-8')) {
                    $this->fail("CSVの{$line}行目の列数または文字コードを確認してください。");
                }
                [$id, $key, , , $minimum, $feedback, $operation] = $cells;
                $rows[] = [trim($id), trim($key), trim($minimum), $this->unescapeCell($feedback), trim($operation)];
            }

            return $rows;
        } finally {
            fclose($input);
        }
    }

    public function preview(int $quizId, array $rows): array
    {
        return $this->plan(YuyuQuiz::findOrFail($quizId), $rows)['changes'];
    }

    public function save(int $quizId, array $rows, ?int $userId): int
    {
        return DB::transaction(function () use ($quizId, $rows, $userId) {
            $quiz = YuyuQuiz::lockForUpdate()->findOrFail($quizId);
            $plan = $this->plan($quiz, $rows);
            $questionEdits = [];
            foreach ($plan['updates'] as $id => $values) {
                $target = $plan['targets'][$id];
                if (isset($target['question'])) {
                    $questionEdits[$target['question']->id][$target['response']->id] = $values[''] ?? null;
                    continue;
                }
                $rules = [];
                foreach ($values as $minimum => $text) {
                    $rules[] = $minimum . ': ' . $text;
                }
                $target['record']->feedback_rules = QuizResponseEvaluation::parseRules(implode("\n", $rules));
                $target['record']->save();
            }
            foreach ($questionEdits as $questionId => $edits) {
                $question = $quiz->pages->flatMap->questions->firstWhere('id', $questionId);
                $this->saveQuestionFeedback($question, $edits, $userId);
            }

            return count($plan['changes']);
        });
    }

    private function targets(YuyuQuiz $quiz): array
    {
        $quiz->load([
            'category_groups.categories',
            'pages.questions.current_revision.choices',
            'pages.questions.current_revision.correct_answers',
        ]);

        $targets = ['全体-' . $quiz->id => $this->ruleTarget($quiz, '全体')];
        foreach ($quiz->category_groups as $group) {
            foreach ($group->categories as $category) {
                $targets['カテゴリー-' . $category->id] = $this->ruleTarget($category, $group->name . ' / ' . $category->name);
            }
        }
        foreach ($quiz->pages as $page) {
            foreach ($page->questions as $question) {
                $revision = $question->current_revision;
                if (!$revision) {
                    continue;
                }
                $questionText = trim(html_entity_decode(strip_tags($revision->question_text), ENT_QUOTES, 'UTF-8'));
                foreach (QuizResponseEvaluation::responses($revision) as $response) {
                    $choice = $revision->question_type === 'single_choice';
                    $id = ($choice ? '選択肢-' : '短答-') . $response->id;
                    $targets[$id] = [
                        'question' => $question, 'response' => $response,
                        'label' => $page->title . ' / 設問' . $question->sequence . ' ' . $questionText
                            . ($revision->question_type === 'multiple_word' ? ' / 回答欄' . $response->answer_group : '')
                            . ' / ' . ($choice ? $response->label : $response->answer_text),
                        'points' => $response->response_points ?? '',
                        'values' => ['' => $response->response_feedback ?? ''],
                        'key' => 'v-' . hash('sha256', serialize([$quiz->id, $revision->id, $response->getAttributes()])),
                    ];
                }
            }
        }

        return $targets;
    }

    private function ruleTarget($record, string $label): array
    {
        $values = [];
        foreach ($record->feedback_rules ?? [] as $rule) {
            $values[number_format($rule['minimum'], 2, '.', '')] = $rule['text'];
        }

        return [
            'record' => $record, 'label' => $label, 'points' => '', 'values' => $values,
            'key' => 'v-' . hash('sha256', serialize([$record->getTable(), $record->id, $label, $values])),
        ];
    }

    private function plan(YuyuQuiz $quiz, array $rows): array
    {
        $targets = $this->targets($quiz);
        $updates = [];
        $changes = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            if (!$row) {
                continue;
            }
            [$id, $key, $minimum, $text, $operation] = $row;
            $text = trim($text);
            $line = $index + 2;
            $target = $targets[$id] ?? null;
            if (!$target || $key !== $target['key']) {
                $this->fail("CSVの{$line}行目の対象が見つからないか、出力後に変更されました。最新のCSVをダウンロードしてください。");
            }
            if (!in_array($operation, ['', '削除'], true)) {
                $this->fail("CSVの{$line}行目の操作欄は空欄または「削除」にしてください。");
            }
            if (isset($target['record'])) {
                if (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D', $minimum) || preg_match('/\R/u', $text)) {
                    $this->fail("CSVの{$line}行目の下限点または所見を確認してください。得点別所見には改行を入れず、下限点は0以上・小数第2位までで入力してください。");
                }
                $minimum = number_format((float) $minimum, 2, '.', '');
            } elseif ($minimum !== '' || mb_strlen($text) > 2000) {
                $this->fail("CSVの{$line}行目は下限点を空欄にし、所見を2000文字以内で入力してください。");
            }
            if (isset($seen[$id][$minimum])) {
                $this->fail("CSVの{$line}行目は対象と下限点が重複しています。");
            }
            $seen[$id][$minimum] = true;
            $before = $target['values'][$minimum] ?? '';
            $after = $operation === '削除' ? '' : $text;
            if ($before === $after || ($operation === '' && $after === '')) {
                continue;
            }
            $values = $updates[$id] ?? $target['values'];
            if ($after === '') {
                unset($values[$minimum]);
            } else {
                $values[$minimum] = $after;
            }
            $updates[$id] = $values;
            $changes[] = [
                'line' => $line, 'label' => $target['label'], 'minimum' => $minimum,
                'operation' => $after === '' ? '削除' : ($before === '' ? '追加' : '更新'),
                'before' => $before, 'after' => $after,
            ];
        }
        $this->validateUpdates($targets, $updates);

        return compact('targets', 'updates', 'changes');
    }

    private function validateUpdates(array $targets, array $updates): void
    {
        $checked = [];
        foreach ($updates as $id => $values) {
            $target = $targets[$id];
            if (isset($target['record'])) {
                $length = 0;
                foreach ($values as $minimum => $text) {
                    $length += mb_strlen($minimum . ': ' . $text) + 1;
                }
                if ($length > 12001) {
                    $this->fail($target['label'] . 'の得点別所見は合計12000文字以内で入力してください。');
                }
                continue;
            }
            $revision = $target['question']->current_revision;
            if (!in_array($revision->question_type, ['word', 'multiple_word'], true) || isset($checked[$revision->id])) {
                continue;
            }
            $checked[$revision->id] = true;
            $definitions = [];
            foreach ($revision->correct_answers as $response) {
                $text = QuizResponseEvaluation::normalizeText($response->answer_text, $revision->normalization_options);
                $responseId = '短答-' . $response->id;
                $feedback = array_key_exists($responseId, $updates)
                    ? ($updates[$responseId][''] ?? '')
                    : ($response->response_feedback ?? '');
                $definition = [$response->response_points, $feedback];
                $group = $revision->question_type === 'multiple_word' ? $response->answer_group : 1;
                if (isset($definitions[$group][$text]) && $definitions[$group][$text] !== $definition) {
                    $this->fail($target['label'] . 'と同じ文字列に照合される短答候補は、配点と所見をそろえてください。');
                }
                $definitions[$group][$text] = $definition;
            }
        }
    }

    private function saveQuestionFeedback($question, array $edits, ?int $userId): void
    {
        $revision = $question->current_revision;
        $copy = $revision->replicate();
        $copy->revision_no = (int) $question->revisions()->max('revision_no') + 1;
        $copy->created_id = $userId;
        $copy->save();

        foreach (['choices', 'correct_answers', 'category_assignments'] as $relation) {
            foreach ($revision->{$relation} as $source) {
                $item = $source->replicate();
                $item->question_revision_id = $copy->id;
                if ($relation !== 'category_assignments' && array_key_exists($source->id, $edits)) {
                    $item->response_feedback = $edits[$source->id];
                }
                $item->save();
            }
        }
        $question->current_revision_id = $copy->id;
        $question->save();
    }

    private function escapeCell(string $value): string
    {
        return preg_match("/^(?:'|[=+@-]|[\\t\\r\\n])/", $value) ? "'" . $value : $value;
    }

    private function unescapeCell(string $value): string
    {
        if ($value !== '' && $value[0] === "'" && $this->escapeCell(substr($value, 1)) === $value) {
            return substr($value, 1);
        }

        return $value;
    }

    private function fail(string $message): void
    {
        throw ValidationException::withMessages(['feedback_csv' => $message]);
    }
}
