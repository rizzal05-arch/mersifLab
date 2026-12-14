<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\ClassModel;
use App\Models\Module;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CourseProgressRecalculationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('module_completions');
        Schema::dropIfExists('certificates');
        Schema::dropIfExists('class_student');
        Schema::dropIfExists('modules');
        Schema::dropIfExists('chapters');
        Schema::dropIfExists('classes');
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('role');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::create('classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('category');
            $table->decimal('price', 10, 2)->default(0);
            $table->string('price_tier')->nullable();
            $table->string('status');
            $table->boolean('is_published')->default(false);
            $table->text('admin_feedback')->nullable();
            $table->integer('total_duration')->default(0);
            $table->timestamp('last_approval_requested_at')->nullable();
            $table->timestamps();
        });

        Schema::create('chapters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_id')->constrained('classes')->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->boolean('is_published')->default(false);
            $table->integer('order')->default(0);
            $table->integer('total_duration')->default(0);
            $table->timestamps();
        });

        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chapter_id')->constrained('chapters')->cascadeOnDelete();
            $table->string('title');
            $table->string('type');
            $table->longText('content')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->string('video_url')->nullable();
            $table->integer('duration')->nullable();
            $table->integer('estimated_duration')->default(0);
            $table->integer('order')->default(0);
            $table->boolean('is_published')->default(false);
            $table->string('approval_status')->default(Module::APPROVAL_PENDING);
            $table->text('admin_feedback')->nullable();
            $table->integer('view_count')->default(0);
            $table->string('mime_type')->nullable();
            $table->integer('file_size')->nullable();
            $table->timestamps();
        });

        Schema::create('class_student', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_id')->constrained('classes')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('enrolled_at')->useCurrent();
            $table->decimal('progress', 5, 2)->default(0);
            $table->timestamp('completed_at')->nullable();
            $table->unique(['class_id', 'user_id']);
            $table->timestamps();
        });

        Schema::create('module_completions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('module_id')->constrained('modules')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('class_id')->constrained('classes')->cascadeOnDelete();
            $table->timestamp('completed_at')->useCurrent();
            $table->unique(['module_id', 'user_id']);
            $table->timestamps();
        });

        Schema::create('certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('course_id')->constrained('classes')->cascadeOnDelete();
            $table->string('certificate_code')->unique();
            $table->timestamp('issued_at')->nullable();
            $table->string('file_path')->nullable();
            $table->string('status')->default('active');
            $table->text('revoke_reason')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action');
            $table->text('description');
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('properties')->nullable();
            $table->timestamps();
        });
    }

    public function test_approval_recalculates_progress_for_all_enrolled_students(): void
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $student = User::factory()->create(['role' => 'student']);
        $otherStudent = User::factory()->create(['role' => 'student']);

        $course = ClassModel::create([
            'teacher_id' => $teacher->id,
            'name' => 'Published course',
            'category' => 'development',
            'status' => ClassModel::STATUS_PUBLISHED,
            'is_published' => true,
        ]);
        $chapter = $course->chapters()->create([
            'title' => 'Published chapter',
            'is_published' => true,
        ]);

        // 4 approved modules; student completed all of them (100%)
        $modules = collect(range(1, 4))->map(fn ($i) => $chapter->modules()->create([
            'title' => "Module {$i}",
            'type' => Module::TYPE_TEXT,
            'content' => 'Content',
            'estimated_duration' => 5,
            'is_published' => true,
            'approval_status' => Module::APPROVAL_APPROVED,
        ]));

        foreach ($modules as $module) {
            DB::table('module_completions')->insert([
                'module_id' => $module->id,
                'user_id' => $student->id,
                'class_id' => $course->id,
                'completed_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $completedAt = now()->subDay();
        DB::table('class_student')->insert([
            [
                'class_id' => $course->id,
                'user_id' => $student->id,
                'enrolled_at' => now(),
                'progress' => 100,
                'completed_at' => $completedAt,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'class_id' => $course->id,
                'user_id' => $otherStudent->id,
                'enrolled_at' => now(),
                'progress' => 0,
                'completed_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('certificates')->insert([
            'user_id' => $student->id,
            'course_id' => $course->id,
            'certificate_code' => 'CERT-TEST-001',
            'issued_at' => now(),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Teacher adds a 5th module; it stays pending/unpublished until admin approves
        $chapter->modules()->create([
            'title' => 'New module',
            'type' => Module::TYPE_TEXT,
            'content' => 'New content',
            'estimated_duration' => 10,
            'is_published' => false,
            'approval_status' => Module::APPROVAL_PENDING,
        ]);

        $course->approve();

        $studentProgress = DB::table('class_student')
            ->where('class_id', $course->id)
            ->where('user_id', $student->id)
            ->first();
        $otherProgress = DB::table('class_student')
            ->where('class_id', $course->id)
            ->where('user_id', $otherStudent->id)
            ->first();

        // 4 of 5 modules completed => 80%
        $this->assertEquals(80, (float) $studentProgress->progress);
        $this->assertEquals(0, (float) $otherProgress->progress);

        // completed_at and certificate must be untouched
        $this->assertNotNull($studentProgress->completed_at);
        $this->assertEquals(
            $completedAt->toDateTimeString(),
            \Carbon\Carbon::parse($studentProgress->completed_at)->toDateTimeString()
        );
        $this->assertSame(1, DB::table('certificates')->where('course_id', $course->id)->count());
        $this->assertSame('CERT-TEST-001', DB::table('certificates')->value('certificate_code'));
    }
}
