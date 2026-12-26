<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('yuyu_quizzes', function (Blueprint $table) {
            $table->boolean('use_response_points')->default(false);
            $table->boolean('show_feedback')->default(false);
            $table->json('feedback_rules')->nullable();
        });

        Schema::table('yuyu_quiz_categories', function (Blueprint $table) {
            $table->json('feedback_rules')->nullable();
        });

        Schema::table('yuyu_quiz_attempts', function (Blueprint $table) {
            $table->boolean('use_response_points')->default(false);
            $table->json('feedback_snapshot')->nullable();
        });

        Schema::table('yuyu_quiz_choice_revisions', function (Blueprint $table) {
            $table->decimal('response_points', 8, 2)->nullable();
            $table->text('response_feedback')->nullable();
        });

        Schema::table('yuyu_quiz_correct_answer_revisions', function (Blueprint $table) {
            $table->decimal('response_points', 8, 2)->nullable();
            $table->text('response_feedback')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('yuyu_quizzes', function (Blueprint $table) {
            $table->dropColumn(['use_response_points', 'show_feedback', 'feedback_rules']);
        });

        Schema::table('yuyu_quiz_categories', function (Blueprint $table) {
            $table->dropColumn(['feedback_rules']);
        });

        Schema::table('yuyu_quiz_attempts', function (Blueprint $table) {
            $table->dropColumn(['use_response_points', 'feedback_snapshot']);
        });

        Schema::table('yuyu_quiz_choice_revisions', function (Blueprint $table) {
            $table->dropColumn(['response_points', 'response_feedback']);
        });

        Schema::table('yuyu_quiz_correct_answer_revisions', function (Blueprint $table) {
            $table->dropColumn(['response_points', 'response_feedback']);
        });
    }
};
