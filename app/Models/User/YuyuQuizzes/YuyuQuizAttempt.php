<?php

namespace App\Models\User\YuyuQuizzes;

use App\User;
use App\Models\Common\Frame;
use App\Models\Common\Page;
use Illuminate\Database\Eloquent\Model;

class YuyuQuizAttempt extends Model
{

    protected $guarded = ['id'];

    protected $casts = [
        'feedback_snapshot' => 'array',
        'use_response_points' => 'boolean',
        'attempt_no' => 'integer',
        'started_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'submitted_at' => 'datetime',
        'graded_at' => 'datetime',
        'expires_at' => 'datetime',
        'elapsed_seconds' => 'integer',
        'total_score' => 'decimal:2',
        'effective_max_score' => 'decimal:2',
        'score_rate' => 'decimal:2',
        'passing_score_snapshot' => 'decimal:2',
        'passing_rate_snapshot' => 'decimal:2',
        'time_limit_minutes_snapshot' => 'integer',
        'is_preview' => 'boolean',
    ];

    public function quiz()
    {
        return $this->belongsTo(YuyuQuiz::class, 'quiz_id', 'id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function page()
    {
        return $this->belongsTo(Page::class, 'page_id', 'id');
    }

    public function frame()
    {
        return $this->belongsTo(Frame::class, 'frame_id', 'id');
    }

    public function attempt_pages()
    {
        return $this->hasMany(YuyuQuizAttemptPage::class, 'quiz_attempt_id', 'id')
            ->orderBy('display_sequence')
            ->orderBy('id');
    }

    public function answers()
    {
        return $this->hasMany(YuyuQuizAnswer::class, 'quiz_attempt_id', 'id');
    }

    public function scopeForUser($query, $user_id)
    {
        return $query->where('user_id', $user_id);
    }

    public function scopeInProgress($query)
    {
        return $query->where('status', 'in_progress');
    }
}
