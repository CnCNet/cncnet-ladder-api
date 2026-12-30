<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class MatchReportMessage extends Model
{
    public const KIND_REPORT = 'report';
    public const KIND_FOLLOW_UP = 'follow_up';
    public const KIND_WASHED = 'washed';

    protected $fillable = ['match_report_thread_id', 'match_report_id', 'kind', 'body', 'evidence_links'];

    // JSON encoding stores emoji as ASCII escapes, which survive the connection's 3-byte utf8.
    protected $casts = [
        'body' => 'json',
        'evidence_links' => 'json',
        'posted_at' => 'datetime',
        'next_attempt_at' => 'datetime',
        'failed_at' => 'datetime',
        'attempts' => 'integer',
    ];

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('posted_at')->whereNull('failed_at');
    }

    public function status(): string
    {
        if ($this->posted_at !== null)
        {
            return 'delivered';
        }

        return $this->failed_at !== null ? 'failed' : 'pending';
    }

    public function thread()
    {
        return $this->belongsTo(MatchReportThread::class, 'match_report_thread_id');
    }

    public function report()
    {
        return $this->belongsTo(MatchReport::class, 'match_report_id');
    }
}
