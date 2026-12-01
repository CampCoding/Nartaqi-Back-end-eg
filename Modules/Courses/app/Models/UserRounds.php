<?php

namespace Modules\Courses\Models;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Modules\Authentication\Models\Student;

// use Modules\Courses\Database\Factories\UserRoundsFactory;

class UserRounds extends Model
{
    use HasFactory;

    protected $table = 'student_rounds';
    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'student_id',
        'round_id',
        'payment_id',
        'day',
        'time',
        'status', // active, inactive, completed
        'end_date'
    ];
    public function round()
    {
        return $this->belongsTo(Rounds::class, 'round_id');
    }

    public function student()
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    /**
     * One enrollment at a time for a student in a round: a second click (or a repeated request)
     * while the first is still running used to create a second subscription.
     */
    public static function enrollmentLock(int $studentId, int $roundId): Lock
    {
        return Cache::store('file')->lock("enroll:{$studentId}:{$roundId}", 15);
    }

    /** Still valid: active and not past its end date (no end date = no expiry). */
    public function isCurrent(): bool
    {
        return $this->status === 'active'
            && (blank($this->end_date) || substr((string) $this->end_date, 0, 10) >= now()->toDateString());
    }

    /**
     * The subscription to keep when a student has several for the same round:
     * the paid one, then an active one, then the one ending last, then the oldest.
     */
    public static function keeperOf(Collection $rows): self
    {
        return $rows->sort(function ($a, $b) {
            return [blank($a->payment_id), $a->status !== 'active', (string) $b->end_date, $a->id]
                <=> [blank($b->payment_id), $b->status !== 'active', (string) $a->end_date, $b->id];
        })->first();
    }
    // protected static function newFactory(): UserRoundsFactory
    // {
    //     // return UserRoundsFactory::new();
    // }
}
