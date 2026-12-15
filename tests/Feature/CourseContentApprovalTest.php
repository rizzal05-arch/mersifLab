<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\ClassModel;
use App\Models\Module;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CourseContentApprovalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_new_chapter_stays_hidden_until_course_reapproval(): void
    {
        [$teacher, $course] = $this->createPublishedCourse();

        $this->actingAs($teacher)
            ->post(route('teacher.chapters.store', $course), [
                'title' => 'New chapter',
                'description' => 'Chapter awaiting review',
                'is_published' => true,
            ])
            ->assertRedirect();

        $chapter = Chapter::where('class_id', $course->id)
            ->where('title', 'New chapter')
            ->firstOrFail();

        $this->assertFalse($chapter->is_published);
        $this->assertTrue($course->fresh()->canRequestApproval());
        $this->assertTrue($course->fresh()->is_published);

        $this->actingAs($teacher)
            ->post(route('teacher.classes.request-approval', $course))
            ->assertRedirect();

        $course->refresh();
        $this->assertSame(ClassModel::STATUS_PENDING_APPROVAL, $course->status);
        $this->assertTrue($course->is_published);

        $course->approve();

        $this->assertTrue($chapter->fresh()->is_published);
        $this->assertSame(ClassModel::STATUS_PUBLISHED, $course->fresh()->status);
    }

    public function test_student_chapter_count_excludes_unapproved_chapters(): void
    {
        [, $course, $chapter] = $this->createPublishedCourse();

        $course->chapters()->create([
            'title' => 'Pending chapter',
            'description' => 'Waiting for approval',
            'is_published' => false,
        ]);

        $courseWithPublishedChapterCount = ClassModel::withCount([
            'publishedChapters as chapters_count',
        ])->findOrFail($course->id);

        $this->assertSame(1, $courseWithPublishedChapterCount->chapters_count);
        $this->assertTrue($chapter->is_published);
    }

    public function test_student_course_duration_excludes_unapproved_content(): void
    {
        [, $course, $chapter] = $this->createPublishedCourse();

        $chapter->modules()->create([
            'title' => 'Pending module',
            'type' => Module::TYPE_TEXT,
            'content' => 'Waiting for approval',
            'estimated_duration' => 45,
            'is_published' => false,
            'approval_status' => Module::APPROVAL_PENDING,
        ]);

        $unpublishedChapter = $course->chapters()->create([
            'title' => 'Pending chapter',
            'description' => 'Waiting for approval',
            'is_published' => false,
        ]);
        $unpublishedChapter->modules()->create([
            'title' => 'Approved module in pending chapter',
            'type' => Module::TYPE_TEXT,
            'content' => 'Hidden with its chapter',
            'estimated_duration' => 60,
            'is_published' => true,
            'approval_status' => Module::APPROVAL_APPROVED,
        ]);

        $courseWithPublishedDuration = ClassModel::withSum(
            'publishedModules as student_total_duration',
            'estimated_duration'
        )->findOrFail($course->id);

        $this->assertSame(5, $courseWithPublishedDuration->total_duration_minutes);

        $chapterWithPublishedModules = Chapter::with(['modules' => function ($query) {
            $query->where('modules.is_published', true)
                ->where('modules.approval_status', Module::APPROVAL_APPROVED);
        }])->findOrFail($chapter->id);

        $this->assertSame('5 menit', $chapterWithPublishedModules->formatted_total_duration);
    }

    public function test_new_and_updated_modules_wait_for_admin_approval(): void
    {
        [$teacher, $course, $chapter, $module] = $this->createPublishedCourse();

        $this->actingAs($teacher)
            ->post(route('teacher.modules.store.text', $chapter), [
                'title' => 'New module',
                'content' => 'New content',
                'estimated_duration' => 10,
                'is_published' => true,
            ])
            ->assertRedirect();

        $newModule = Module::where('chapter_id', $chapter->id)
            ->where('title', 'New module')
            ->firstOrFail();

        $this->assertFalse($newModule->is_published);
        $this->assertSame(Module::APPROVAL_PENDING, $newModule->approval_status);

        $this->actingAs($teacher)
            ->put(route('teacher.modules.update', [$chapter, $module]), [
                'title' => 'Updated module',
                'content' => 'Updated content',
                'is_published' => true,
            ])
            ->assertRedirect();

        $module->refresh();
        $this->assertFalse($module->is_published);
        $this->assertSame(Module::APPROVAL_PENDING, $module->approval_status);
        $this->assertTrue($course->fresh()->canRequestApproval());

        $course->requestApproval();
        $course->reject('Please revise this content.');

        $course->refresh();
        $this->assertSame(ClassModel::STATUS_PUBLISHED, $course->status);
        $this->assertTrue($course->is_published);
        $this->assertFalse($module->fresh()->is_published);
        $this->assertSame(Module::APPROVAL_PENDING, $module->fresh()->approval_status);
    }

    public function test_instructor_api_also_stages_modules_for_approval(): void
    {
        [$teacher, , $chapter] = $this->createPublishedCourse();

        $this->actingAs($teacher)
            ->postJson("/instructor/chapters/{$chapter->id}/modules", [
                'title' => 'API module',
                'type' => Module::TYPE_TEXT,
                'content' => 'API content',
                'is_published' => true,
            ])
            ->assertCreated();

        $module = Module::where('chapter_id', $chapter->id)
            ->where('title', 'API module')
            ->firstOrFail();

        $this->assertFalse($module->is_published);
        $this->assertSame(Module::APPROVAL_PENDING, $module->approval_status);

        $otherTeacher = User::factory()->create(['role' => 'teacher']);
        $this->actingAs($otherTeacher)
            ->postJson("/instructor/chapters/{$chapter->id}/modules", [
                'title' => 'Unauthorized module',
                'type' => Module::TYPE_TEXT,
                'content' => 'Should not be saved',
            ])
            ->assertForbidden();
    }

    private function createPublishedCourse(): array
    {
        $teacher = User::factory()->create(['role' => 'teacher']);
        $course = ClassModel::create([
            'teacher_id' => $teacher->id,
            'name' => 'Published course',
            'category' => 'development',
            'status' => ClassModel::STATUS_PUBLISHED,
            'is_published' => true,
        ]);
        $chapter = $course->chapters()->create([
            'title' => 'Published chapter',
            'description' => 'Approved chapter',
            'is_published' => true,
        ]);
        $module = $chapter->modules()->create([
            'title' => 'Published module',
            'type' => Module::TYPE_TEXT,
            'content' => 'Approved content',
            'estimated_duration' => 5,
            'is_published' => true,
            'approval_status' => Module::APPROVAL_APPROVED,
        ]);

        return [$teacher, $course, $chapter, $module];
    }
}
