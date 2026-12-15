<?php

namespace Tests\Feature;

use Tests\TestCase;

class MyCoursesButtonLabelTest extends TestCase
{
    public function test_my_courses_button_label_changes_with_progress()
    {
        $blade = file_get_contents(resource_path('views/profile/my-courses.blade.php'));

        // All three labels must exist for the three progress states
        $this->assertStringContainsString('Start Learning', $blade);
        $this->assertStringContainsString('Continue Learning', $blade);
        $this->assertStringContainsString('Learning Again', $blade);

        // Label is driven by $progress thresholds: >= 100 and > 0
        $this->assertMatchesRegularExpression('/@if\\s*\\(\\$progress\\s*>=\\s*100\\)/', $blade);
        $this->assertMatchesRegularExpression('/@elseif\\s*\\(\\$progress\\s*>\\s*0\\)/', $blade);

        // "Learning Again" must be the >= 100 branch, "Continue Learning" the middle branch
        $this->assertMatchesRegularExpression(
            '/@if\\s*\\(\\$progress\\s*>=\\s*100\\)[^@]*Learning Again[^@]*@elseif\\s*\\(\\$progress\\s*>\\s*0\\)[^@]*Continue Learning[^@]*@else[^@]*Start Learning/is',
            $blade
        );
    }
}
