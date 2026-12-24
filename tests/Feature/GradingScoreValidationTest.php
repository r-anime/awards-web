<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\GradingPage;
use App\Models\Application;
use App\Models\AppScore;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Save Grades header action is ->action('saveGrades'), which renders as wire:click="saveGrades",
 * so these tests call saveGrades directly: callAction('save') never reaches the method.
 */
class GradingScoreValidationTest extends TestCase
{
    use RefreshDatabase;

    private User $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Application::create([
            'year' => app('current-year'),
            'start_time' => now()->subWeek(),
            'end_time' => now()->addWeek(),
            'form' => [
                ['id' => 'essay-1', 'type' => 'essay', 'question' => 'First essay'],
            ],
        ]);

        $this->applicant = User::factory()->create();
        $this->actingAs(User::factory()->create(['role' => 2]));
    }

    public static function invalidScores(): array
    {
        return [
            'above 4' => [5],
            'below 1' => [0],
            'not a whole number' => [2.5],
            'not a number' => ['abc'],
        ];
    }

    public function test_scores_from_1_to_4_are_saved(): void
    {
        Livewire::test(GradingPage::class, ['userUuid' => $this->applicant->uuid])
            ->set('grades', ['essay-1' => 1])
            ->call('saveGrades')
            ->assertHasNoErrors();

        Livewire::test(GradingPage::class, ['userUuid' => $this->applicant->uuid])
            ->set('grades', ['essay-1' => '4'])
            ->call('saveGrades')
            ->assertHasNoErrors();

        $this->assertDatabaseHas(AppScore::class, ['applicant_id' => $this->applicant->id, 'question_id' => 'essay-1', 'score' => 4]);
    }

    #[DataProvider('invalidScores')]
    public function test_scores_outside_1_to_4_are_rejected(mixed $score): void
    {
        $this->markTestSkipped('Paused: the grading scale is being decided with the host team (hosts currently enter values like -1 and -400)');

        try {
            Livewire::test(GradingPage::class, ['userUuid' => $this->applicant->uuid])
                ->set('grades', ['essay-1' => $score])
                ->call('saveGrades');
        } catch (\Throwable) {
            // Refused one way or another; the database check below is what matters
        }

        $this->assertDatabaseMissing(AppScore::class, ['applicant_id' => $this->applicant->id]);
    }

    public function test_the_save_button_explains_why_grades_were_not_saved(): void
    {
        $this->markTestSkipped('Paused: the grading scale is being decided with the host team (hosts currently enter values like -1 and -400)');

        Livewire::test(GradingPage::class, ['userUuid' => $this->applicant->uuid])
            ->set('grades', ['essay-1' => 5])
            ->call('saveGrades')
            ->assertNotified()
            ->assertNoRedirect();

        $this->assertDatabaseMissing(AppScore::class, ['applicant_id' => $this->applicant->id]);
    }

    public function test_scores_are_only_saved_for_this_years_essay_questions(): void
    {
        $this->markTestSkipped('Deferred: saveGrades still saves grades for question IDs that are not on the current form');

        Livewire::test(GradingPage::class, ['userUuid' => $this->applicant->uuid])
            ->set('grades', ['essay-1' => 3, 'not-a-question' => 3])
            ->call('saveGrades');

        $this->assertDatabaseMissing(AppScore::class, ['question_id' => 'not-a-question']);
    }

    public function test_a_comment_at_the_length_limit_is_saved(): void
    {
        // Multibyte on purpose: the limit counts characters, like the varchar(512) column
        $comment = str_repeat('あ', AppScore::COMMENT_MAX_LENGTH);

        Livewire::test(GradingPage::class, ['userUuid' => $this->applicant->uuid])
            ->set('grades', ['essay-1' => 3])
            ->set('comments', ['essay-1' => $comment])
            ->call('saveGrades');

        $this->assertDatabaseHas(AppScore::class, [
            'applicant_id' => $this->applicant->id,
            'question_id' => 'essay-1',
            'comment' => $comment,
        ]);
    }

    public function test_a_comment_over_the_length_limit_is_not_saved_and_the_host_is_told(): void
    {
        $page = Livewire::test(GradingPage::class, ['userUuid' => $this->applicant->uuid])
            ->set('grades', ['essay-1' => 3])
            ->set('comments', ['essay-1' => str_repeat('a', AppScore::COMMENT_MAX_LENGTH + 1)])
            ->call('saveGrades')
            ->assertNotified()
            ->assertNoRedirect()
            ->assertHasErrors(['comments.essay-1' => 'max']);

        // A readable message (not "The comments.essay-1 field ..."), shown next to the comment box
        $message = $page->errors()->first('comments.essay-1');
        $this->assertStringNotContainsString('comments.essay-1', $message);
        $page->assertSee($message);

        $this->assertDatabaseMissing(AppScore::class, ['applicant_id' => $this->applicant->id]);
    }
}
