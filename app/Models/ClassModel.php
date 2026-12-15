<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Models\Module;

/**
 * Class Model (Kursus/Pembelajaran)
 * 
 * Relasi:
 * - Teacher: BelongsTo User (1 teacher)
 * - Chapters: HasMany Chapter (banyak chapters)
 * - Modules: HasMany Module (through chapters)
 */
class ClassModel extends Model
{
    protected $table = 'classes';

    protected $fillable = [
        'teacher_id',
        'name',
        'description',
        'category',
        'is_published',
        'is_featured',
        'has_discount',
        'discount',
        'discount_starts_at',
        'discount_ends_at',
        'order',
        'status',
        'admin_feedback',
        'price',
        'total_sales',
        'image',
        'what_youll_learn',
        'requirement',
        'total_duration',
        'includes',
        'price_tier',
        'last_approval_requested_at',
    ];

    /**
     * Boot the model
     */
    protected static function boot()
    {
        parent::boot();

        // Calculate and persist price_tier automatically before saving (2 tiers only)
        static::saving(function ($class) {
            $price = (float) ($class->price ?? 0);
            $tier = null;

            // Desired behaviour:
            // - price <= 50.000 => 'standard'
            // - price > 50.000 => 'premium'
            // Keep null for free/unset prices (0 or null)
            if ($price > 0 && $price <= 50000) {
                $tier = 'standard';
            } elseif ($price > 50000) {
                $tier = 'premium';
            } else {
                $tier = null;
            }

            $class->price_tier = $tier;
        });

        // Recalculate total duration when class is created or updated
        static::created(function ($class) {
            $class->recalculateTotalDuration();
        });

        static::updated(function ($class) {
            // Skip jika hanya total_duration yang berubah (untuk menghindari loop)
            if ($class->isDirty('total_duration') && $class->getDirty() === ['total_duration']) {
                return;
            }
            $class->recalculateTotalDuration();
        });
    }

    protected $casts = [
        'is_published' => 'boolean',
        'is_featured' => 'boolean',
        'price' => 'decimal:2',
        'has_discount' => 'boolean',
        'discount' => 'decimal:2',
        'discount_starts_at' => 'datetime',
        'discount_ends_at' => 'datetime',
        'total_sales' => 'integer',
        'total_duration' => 'integer',
        'includes' => 'array',
        'last_approval_requested_at' => 'datetime',
    ];

    const CATEGORIES = [
        'ai' => 'Artificial Intelligence (AI)',
        'development' => 'Development',
        'marketing' => 'Marketing',
        'design' => 'Design',
        'photography' => 'Photography & Video',
    ];

    // Course Status Constants for Approval Workflow
    const STATUS_DRAFT = 'draft';
    const STATUS_PENDING_APPROVAL = 'pending_approval';
    const STATUS_PUBLISHED = 'published';
    const STATUS_REJECTED = 'rejected';

    /**
     * Get all available status options with labels
     */
    public static function getStatusOptions()
    {
        return [
            self::STATUS_DRAFT => 'Draft',
            self::STATUS_PENDING_APPROVAL => 'Pending Approval',
            self::STATUS_PUBLISHED => 'Published',
            self::STATUS_REJECTED => 'Rejected',
        ];
    }

    /**
     * Get status label with color for UI
     */
    public function getStatusLabelAttribute()
    {
        $statusLabels = [
            self::STATUS_DRAFT => ['text' => 'Draft', 'color' => 'secondary'],
            self::STATUS_PENDING_APPROVAL => ['text' => 'Pending Approval', 'color' => 'warning'],
            self::STATUS_PUBLISHED => ['text' => 'Published', 'color' => 'success'],
            self::STATUS_REJECTED => ['text' => 'Rejected', 'color' => 'danger'],
        ];

        return $statusLabels[$this->status] ?? ['text' => 'Unknown', 'color' => 'secondary'];
    }

    /**
     * Check if course can be requested for approval
     */
    public function canRequestApproval(): bool
    {
        $statusCheck = $this->status === self::STATUS_DRAFT ||
                      $this->status === self::STATUS_REJECTED ||
                      ($this->status === self::STATUS_PUBLISHED && $this->needsReApproval());
        
        $chaptersCount = $this->chapters()->count();
        
        // Count modules more reliably by summing modules from each chapter
        $modulesCount = $this->chapters()->withCount('modules')->get()->sum('modules_count');
        
        // Debug: Log the values to check
        \Log::info("Course ID: {$this->id}, Status: {$this->status}, Status Check: {$statusCheck}, Chapters: {$chaptersCount}, Modules: {$modulesCount}");
        
        return $statusCheck && 
               $chaptersCount > 0 && 
               $modulesCount > 0;
    }

    /**
     * Check if course needs re-approval after changes
     */
    public function needsReApproval(): bool
    {
        return $this->status === self::STATUS_PUBLISHED && 
               ($this->hasPendingChanges() || $this->hasUnapprovedModules());
    }

    /**
     * Check if course has pending changes
     */
    public function hasPendingChanges(): bool
    {
        return $this->chapters()->where('is_published', false)->exists()
            || $this->modules()->where(function ($query) {
                $query->where('modules.approval_status', Module::APPROVAL_PENDING)
                    ->orWhere('modules.is_published', false);
            })->exists();
    }

    /**
     * Check if course has unapproved modules
     */
    public function hasUnapprovedModules(): bool
    {
        return $this->modules()->where('modules.approval_status', '!=', Module::APPROVAL_APPROVED)->exists();
    }

    /**
     * Check if course is pending approval
     */
    public function isPendingApproval(): bool
    {
        return $this->status === self::STATUS_PENDING_APPROVAL;
    }

    /**
     * Check if course is published
     */
    public function isPublishedStatus(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /**
     * Check if course is rejected
     */
    public function isRejected(): bool
    {
        return $this->status === self::STATUS_REJECTED;
    }

    /**
     * Request approval for the course
     */
    public function requestApproval()
    {
        $keepPublished = $this->status === self::STATUS_PUBLISHED && $this->is_published;

        $this->update([
            'status' => self::STATUS_PENDING_APPROVAL,
            'is_published' => $keepPublished,
            'last_approval_requested_at' => now(), // Update timestamp for every approval request
        ]);
    }

    /**
     * Approve course by admin
     */
    public function approve($adminFeedback = null)
    {
        DB::beginTransaction();
        try {
            // Update course status
            $this->update([
                'status' => self::STATUS_PUBLISHED,
                'is_published' => true,
                'admin_feedback' => $adminFeedback,
            ]);

            // Auto-approve all chapters in this course (set published only)
            $chaptersUpdated = DB::table('chapters')
                ->where('class_id', $this->id)
                ->update(['is_published' => true]);

            // Auto-approve all modules in this course
            $modulesUpdated = DB::table('modules')
                ->whereIn('chapter_id', function($query) {
                    $query->select('id')
                        ->from('chapters')
                        ->where('class_id', $this->id);
                })
                ->update([
                    'is_published' => true,
                    'approval_status' => Module::APPROVAL_APPROVED,
                    'admin_feedback' => null,
                    'updated_at' => now()
                ]);

            // Module visibility changed, so enrolled students' progress must be recalculated
            $this->recalculateStudentProgress();

            // Log untuk debugging
            \Log::info("Course {$this->id} approved. Chapters updated: {$chaptersUpdated}, Modules updated: {$modulesUpdated}");

            DB::commit();

            // Clear cache untuk memastikan perubahan terlihat
            \Cache::forget("course_{$this->id}_chapters_modules");
            
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error("Error approving course {$this->id}: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Recalculate progress for all enrolled students in this course.
     *
     * Uses the same rules as EnrollmentController::markComplete():
     * total   = published + approved modules in this course's chapters
     * completed = student's module_completions joined to those modules
     * progress = round((completed / total) * 100, 2), or 0 when total is 0
     *
     * Runs as a single UPDATE so it stays efficient for any number of students.
     * Only touches `progress` and `updated_at` on class_student.
     */
    public function recalculateStudentProgress(): void
    {
        if (!Schema::hasTable('class_student') || !Schema::hasTable('module_completions')) {
            return;
        }

        $totalModules = DB::table('modules')
            ->join('chapters', 'modules.chapter_id', '=', 'chapters.id')
            ->where('chapters.class_id', $this->id)
            ->where('modules.is_published', true)
            ->where('modules.approval_status', Module::APPROVAL_APPROVED)
            ->count();

        DB::update("
            UPDATE class_student
            SET progress = CASE
                    WHEN ? > 0 THEN ROUND((
                        SELECT COUNT(*)
                        FROM module_completions
                        INNER JOIN modules ON module_completions.module_id = modules.id
                        INNER JOIN chapters ON modules.chapter_id = chapters.id
                        WHERE module_completions.class_id = class_student.class_id
                            AND module_completions.user_id = class_student.user_id
                            AND modules.is_published = ?
                            AND modules.approval_status = ?
                    ) * 1.0 / ? * 100, 2)
                    ELSE 0
                END,
                updated_at = ?
            WHERE class_id = ?
        ", [
            $totalModules,
            true,
            Module::APPROVAL_APPROVED,
            $totalModules,
            now(),
            $this->id,
        ]);
    }

    /**
     * Reject course by admin
     */
    public function reject($adminFeedback)
    {
        $wasPublished = $this->is_published;

        $this->update([
            'status' => $wasPublished ? self::STATUS_PUBLISHED : self::STATUS_REJECTED,
            'is_published' => $wasPublished,
            'admin_feedback' => $adminFeedback,
        ]);
    }

    /**
     * Get formatted includes with icons
     */
    public function getFormattedIncludesAttribute()
    {
        if (!$this->includes || !is_array($this->includes)) {
            return [];
        }

        $includeOptions = [
            'video' => [
                'icon' => 'fas fa-video',
                'color' => 'text-primary',
                'text' => 'Video pembelajaran on-demand'
            ],
            'lifetime' => [
                'icon' => 'fas fa-infinity',
                'color' => 'text-success',
                'text' => 'Akses seumur hidup'
            ],
            'certificate' => [
                'icon' => 'fas fa-certificate',
                'color' => 'text-warning',
                'text' => 'Sertifikat penyelesaian'
            ],
            'ai' => [
                'icon' => 'fas fa-robot',
                'color' => 'text-primary',
                'text' => 'Tanya AI Assistant'
            ],
            'mobile' => [
                'icon' => 'fas fa-mobile-alt',
                'color' => 'text-success',
                'text' => 'Akses mobile & tablet'
            ]
        ];

        $formatted = [];
        foreach ($this->includes as $include) {
            if (isset($includeOptions[$include])) {
                $formatted[] = $includeOptions[$include];
            }
        }

        return $formatted;
    }
    public function getCategoryNameAttribute()
    {
        // First try to get from database categories
        try {
            $categories = self::getAvailableCategories();
            return $categories[$this->category] ?? 'Uncategorized';
        } catch (\Exception $e) {
            // Fallback to constant
            return self::CATEGORIES[$this->category] ?? 'Uncategorized';
        }
    }

    /**
     * Determine price tier.
     * Prefer the stored `price_tier` DB value; if missing, derive from `price`.
     * Two tiers used: 'standard' (<= 50.000) and 'premium' (> 50.000).
     */
    public function getPriceTierAttribute()
    {
        // If DB column `price_tier` exists and is set, return it.
        if (array_key_exists('price_tier', $this->attributes) && !is_null($this->attributes['price_tier'])) {
            return $this->attributes['price_tier'];
        }

        $price = $this->price ?? 0;
        if ($price > 0 && $price <= 50000) {
            return 'standard';
        }
        if ($price > 50000) {
            return 'premium';
        }

        return null;
    }

    public function getPriceTierLabelAttribute()
    {
        $tier = $this->price_tier;
        return match($tier) {
            'standard' => 'Standard (Rp <= 50.000)',
            'premium' => 'Premium (Rp > 50.000)',
            default => 'Uncategorized',
        };
    }

    /**
     * Get all available categories (from database, fallback to constant)
     */
    public static function getAvailableCategories()
    {
        try {
            $dbCategories = \App\Models\Category::active()->ordered()->get();
            if ($dbCategories->count() > 0) {
                return $dbCategories->pluck('name', 'slug')->toArray();
            }
        } catch (\Exception $e) {
            // Fallback to constant if table doesn't exist yet
        }
        
        return self::CATEGORIES;
    }

    /**
     * Category relation (belongs to Category by slug)
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category', 'slug');
    }

    /**
     * Get teacher yang punya class ini
     */
    public function teacher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'teacher_id');
    }

    /**
     * Get chapters dalam class ini
     */
    public function chapters(): HasMany
    {
        return $this->hasMany(Chapter::class, 'class_id')
            ->orderBy('order');
    }

    public function publishedChapters(): HasMany
    {
        return $this->chapters()->where('is_published', true);
    }

    /**
     * Get all modules through chapters using hasManyThrough
     */
    public function modules(): \Illuminate\Database\Eloquent\Relations\HasManyThrough
    {
        return $this->hasManyThrough(Module::class, Chapter::class, 'class_id', 'chapter_id');
    }

    public function publishedModules(): \Illuminate\Database\Eloquent\Relations\HasManyThrough
    {
        return $this->modules()
            ->where('chapters.is_published', true)
            ->where('modules.is_published', true)
            ->where('modules.approval_status', Module::APPROVAL_APPROVED);
    }

    /**
     * Get reviews (rating & comment) untuk class ini
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(ClassReview::class, 'class_id');
    }

    /**
     * Scope: hanya published classes
     */
    public function scopePublished($query)
    {
        return $query->where('is_published', true);
    }

    /**
     * Scope: classes dari teacher tertentu
     */
    public function scopeByTeacher($query, $teacherId)
    {
        return $query->where('teacher_id', $teacherId);
    }

    /**
     * Scope: filter by category
     */
    public function scopeByCategory($query, $category)
    {
        return $query->where('category', $category);
    }

    /**
     * Scope: published by category (student view)
     */
    public function scopePublishedByCategory($query, $category)
    {
        return $query->where('is_published', true)
            ->where('category', $category);
    }

    /**
     * Check apakah class bisa di-edit oleh user
     */
    public function canBeEditedBy(User $user): bool
    {
        return $user->isAdmin() || ($user->isTeacher() && $this->teacher_id === $user->id);
    }

    /**
     * Get total modules dalam class
     */
    public function getTotalModulesAttribute()
    {
        return $this->chapters->sum(fn($chapter) => $chapter->modules->count());
    }

    /**
     * Get students yang enroll di class ini (many to many)
     */
    public function students(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(User::class, 'class_student', 'class_id', 'user_id')
            ->withPivot('enrolled_at', 'progress', 'completed_at')
            ->withTimestamps();
    }

    /**
     * Get students yang enroll (untuk withCount) - hanya student role
     */
    public function enrolledStudents(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(User::class, 'class_student', 'class_id', 'user_id')
            ->where('users.role', 'student');
    }

    /**
     * Check apakah student sudah enroll
     */
    public function isEnrolledBy(User $user): bool
    {
        if (!$user || !$user->isStudent()) {
            return false;
        }
        return DB::table('class_student')
            ->where('class_id', $this->id)
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * Recalculate total duration from all chapters
     */
    public function recalculateTotalDuration()
    {
        if (!$this->id) {
            return 0;
        }
        
        $total = (int) (DB::table('chapters')
            ->where('class_id', $this->id)
            ->sum('total_duration') ?? 0);
        
        // Update tanpa trigger event untuk menghindari infinite loop
        if ($this->total_duration != $total) {
            DB::table('classes')
                ->where('id', $this->id)
                ->update(['total_duration' => $total]);
            
            // Update attribute tanpa trigger event
            $this->setAttribute('total_duration', $total);
            
            // Refresh model untuk memastikan data ter-update
            $this->refresh();
        }
        
        return $total;
    }

    /**
     * Get total duration in minutes (calculated from all modules)
     */
    public function getTotalDurationMinutesAttribute()
    {
        if (!$this->id) {
            return 0;
        }
        
        $total = 0;
        
        // Priority 1: Use loaded chapters->modules (most accurate, already filtered by controller)
        if ($this->relationLoaded('chapters') && $this->chapters->count() > 0) {
            foreach ($this->chapters as $chapter) {
                if ($chapter->relationLoaded('modules')) {
                    foreach ($chapter->modules as $module) {
                        $duration = (int) ($module->estimated_duration ?? 0);
                        $total += $duration;
                    }
                }
            }
            // Return total from chapters->modules if we have chapters loaded
            return $total;
        }
        
        // Priority 2: Use loaded modules relationship (already filtered by controller)
        if ($this->relationLoaded('modules') && $this->modules->count() > 0) {
            foreach ($this->modules as $module) {
                $duration = (int) ($module->estimated_duration ?? 0);
                $total += $duration;
            }
            return $total;
        }
        
        if (array_key_exists('student_total_duration', $this->attributes)) {
            return (int) ($this->attributes['student_total_duration'] ?? 0);
        }

        // Priority 3: Fallback to direct query - calculate all modules for accurate total duration
        // Note: Controller now loads all modules, so this should rarely be used
        return (int) ($this->modules()->sum('estimated_duration') ?? 0);
    }

    /**
     * Get formatted total duration
     */
    public function getFormattedTotalDurationAttribute()
    {
        $minutes = $this->total_duration_minutes;
        
        if ($minutes <= 0) {
            return '0 menit';
        }
        
        if ($minutes < 60) {
            return $minutes . ' menit';
        }
        
        $hours = floor($minutes / 60);
        $remainingMinutes = $minutes % 60;
        
        if ($remainingMinutes == 0) {
            return $hours . ' jam';
        }
        
        return $hours . ' jam ' . $remainingMinutes . ' menit';
    }

    /**
     * Get average rating from reviews
     */
    public function getAverageRatingAttribute()
    {
        return round($this->reviews()->avg('rating') ?? 0, 1);
    }

    /**
     * Get discounted price (price after subtracting nominal discount)
     */
    public function getDiscountedPriceAttribute()
    {
        $price = $this->price ?? 0;
        if (!($this->has_discount && $this->discount && $price > 0)) {
            return $price;
        }

        // Check period: discount only active when now is between start and end (if provided)
        $now = \Carbon\Carbon::now();
        if ($this->discount_starts_at && $now->lessThan($this->discount_starts_at)) {
            // Not started yet
            return $price;
        }
        if ($this->discount_ends_at && $now->greaterThan($this->discount_ends_at)) {
            // Already ended
            return $price;
        }

        $discounted = $price - $this->discount;
        return $discounted > 0 ? round($discounted, 2) : 0.00;
    }

    /**
     * Get discount percentage (rounded integer) if available
     */
    public function getDiscountPercentageAttribute()
    {
        $price = $this->price ?? 0;
        $now = \Carbon\Carbon::now();
        if (!($this->has_discount && $this->discount && $price > 0)) {
            return 0;
        }
        // Only report percentage if currently active
        if ($this->discount_starts_at && $now->lessThan($this->discount_starts_at)) {
            return 0;
        }
        if ($this->discount_ends_at && $now->greaterThan($this->discount_ends_at)) {
            return 0;
        }

        return (int) round(($this->discount / $price) * 100);
    }

    /**
     * Get total reviews count
     */
    public function getReviewsCountAttribute()
    {
        return $this->reviews()->count();
    }

    /**
     * Get total sales count (successful purchases only)
     */
    public function getTotalSalesCountAttribute()
    {
        return $this->purchases()->where('status', 'success')->count();
    }

    /**
     * Get purchases for this course
     */
    public function purchases(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Purchase::class, 'class_id');
    }
}
