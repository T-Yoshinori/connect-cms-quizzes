<?php

namespace App\Plugins\User\Yuyuquizzes\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

use App\Models\User\YuyuQuizzes\YuyuQuiz;
use App\Models\User\YuyuQuizzes\YuyuQuizCategoryGroup;
use App\Models\User\YuyuQuizzes\YuyuQuizCategory;

class QuizCategoryService
{
    public function save(int $quiz_id, array $groups): void
    {
        DB::transaction(function () use ($quiz_id, $groups) {
            $quiz = YuyuQuiz::lockForUpdate()->findOrFail($quiz_id);

            if (!$quiz->use_category_scoring) {
                throw ValidationException::withMessages([
                    'groups' => 'カテゴリー別採点が「使用しない」のため保存できません。',
                ]);
            }

            foreach (array_values($groups) as $group_index => $group_data) {
                $group_id = !empty($group_data['id'])
                    ? (int) $group_data['id']
                    : null;

                if ($group_id) {
                    $group = YuyuQuizCategoryGroup::query()
                        ->where('quiz_id', $quiz->id)
                        ->lockForUpdate()
                        ->find($group_id);

                    if (!$group) {
                        throw ValidationException::withMessages([
                            "groups.{$group_index}.id" =>
                                '他の小テストのカテゴリーグループは変更できません。',
                        ]);
                    }
                } else {
                    $group = new YuyuQuizCategoryGroup();
                    $group->quiz_id = $quiz->id;
                }

                $group->name = trim((string) $group_data['name']);
                $group->sequence = max(1, (int) $group_data['sequence']);
                $group->is_active = !empty($group_data['is_active']);
                $group->save();

                foreach (array_values($group_data['categories'] ?? []) as $category_index => $category_data) {
                    $category_id = !empty($category_data['id'])
                        ? (int) $category_data['id']
                        : null;

                    if ($category_id) {
                        $category = YuyuQuizCategory::query()
                            ->where('quiz_category_group_id', $group->id)
                            ->lockForUpdate()
                            ->find($category_id);

                        if (!$category) {
                            throw ValidationException::withMessages([
                                "groups.{$group_index}.categories.{$category_index}.id" =>
                                    '他のグループのカテゴリー項目は変更できません。',
                            ]);
                        }
                    } else {
                        $category = new YuyuQuizCategory();
                        $category->quiz_category_group_id = $group->id;
                    }

                    $category->name = trim((string) $category_data['name']);
                    $category->sequence = max(1, (int) $category_data['sequence']);
                    $category->is_active = !empty($category_data['is_active']);
                    if (array_key_exists('feedback_rules', $category_data)) {
                        $category->feedback_rules = QuizResponseEvaluation::parseRules($category_data['feedback_rules']);
                    }
                    $category->save();
                }
            }
        });
    }

    public function unassignedQuestionCount(int $quiz_id): int
    {
        return (int) DB::table('yuyu_quiz_questions')
            ->join('yuyu_quiz_pages', 'yuyu_quiz_pages.id', '=', 'yuyu_quiz_questions.quiz_page_id')
            ->leftJoin(
                'yuyu_quiz_question_revision_categories',
                'yuyu_quiz_question_revision_categories.question_revision_id',
                '=',
                'yuyu_quiz_questions.current_revision_id'
            )
            ->where('yuyu_quiz_pages.quiz_id', $quiz_id)
            ->whereNull('yuyu_quiz_pages.deleted_at')
            ->whereNull('yuyu_quiz_questions.deleted_at')
            ->where('yuyu_quiz_questions.status', 'active')
            ->whereNull('yuyu_quiz_question_revision_categories.id')
            ->distinct()
            ->count('yuyu_quiz_questions.id');
    }
}
