<?php

namespace App\Models;

use App\Support\UnicodeText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SavedFolder extends Model
{
    use HasFactory;

    public const UNNAMED_FOLDER_NAME = 'قائمة محفوظة';

    protected $fillable = [
        'user_id',
        'name',
        'normalized_name',
        'client_request_id',
    ];

    public function getNameAttribute(?string $value): string
    {
        return $value === null || $value === '' ? self::UNNAMED_FOLDER_NAME : $value;
    }

    public static function normalizeName(mixed $name): string
    {
        $clean = self::cleanName($name);

        return mb_strtolower($clean !== '' ? $clean : self::UNNAMED_FOLDER_NAME, 'UTF-8');
    }

    public static function cleanName(mixed $name): string
    {
        $clean = UnicodeText::clean($name, false);

        return $clean === config('learner_contracts.saved_folders.watch_later_label')
            ? (string) config('learner_contracts.saved_folders.watch_later_name')
            : $clean;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOwnedBy(Builder $query, User $owner): Builder
    {
        return $query->where('saved_folders.user_id', $owner->id);
    }

    /**
     * Get the user that owns the saved folder.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the lessons saved in this folder.
     */
    public function lessons(): BelongsToMany
    {
        return $this->belongsToMany(Lesson::class, 'saved_folder_lessons')
            ->withTimestamps();
    }
}
