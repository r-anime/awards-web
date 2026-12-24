<?php

namespace App\Filament\Admin\Pages;

use App\Models\Application;
use App\Models\AppAnswer;
use App\Models\AppScore;
use App\Models\Category;
use App\Models\Option;
use App\Models\User;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Section;
use Filament\Forms\Form;
use Filament\Pages\Page;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class GradingPage extends Page
{
    protected static string | \BackedEnum | null $navigationIcon = 'heroicon-o-academic-cap';
    
    protected string $view = 'filament.admin.pages.grading-page';
    
    protected static ?string $title = 'Grade Applications';
    
    protected static ?string $navigationLabel = 'Grade Applications';
    
    protected static ?int $navigationSort = 3;
    
    protected static ?string $slug = 'application/grading/{userUuid?}';
    
    protected static bool $shouldRegisterNavigation = false;
    
    public ?User $ungradedApplication = null;
    public array $grades = [];
    public array $comments = [];
    public ?string $userUuid = null;
    
    public static function canAccess(): bool
    {
        return auth()->check() && auth()->user()->role >= 2;
    }
    
    // Hosts see applicant names outside grading (Juror Allocations, the dashboard) when show_applicant_names_to_hosts is on
    public static function canSeeApplicantNames(): bool
    {
        $role = (int) auth()->user()->role;
        return $role >= 3
            || ($role >= 2 && Option::get('show_applicant_names_to_hosts', 'false') === 'true');
    }

    // Hosts grade blind unless show_applicant_names_while_grading is also on, which only counts
    // while show_applicant_names_to_hosts is on (affects Grading Page and Grading Overview)
    public static function canSeeNamesWhileGrading(): bool
    {
        return (int) auth()->user()->role >= 3
            || (static::canSeeApplicantNames() && Option::get('show_applicant_names_while_grading', 'false') === 'true');
    }

    public static function getUrlForUser(string $userUuid, array $parameters = [], bool $isAbsolute = true): string
    {
        return static::getUrl(array_merge($parameters, ['userUuid' => $userUuid]), $isAbsolute);
    }
    
    public function mount(?string $userUuid = null): void
    {
        $this->userUuid = $userUuid;
        $this->loadUngradedApplication();
    }
    
    public function loadUngradedApplication(): void
    {
        // If a specific user UUID is provided, grade that user
        if ($this->userUuid) {
            $this->ungradedApplication = User::where('uuid', $this->userUuid)->first();
            if ($this->ungradedApplication) {
                $this->loadExistingGrades();
            }
            return;
        }
        
        // Get the latest application
        $application = Application::orderBy('year', 'desc')->first();
        
        if (!$application) {
            return;
        }
        
        $essayQuestionIds = [];
        if ($application->form) {
            foreach ($application->form as $question) {
                if ($question['type'] === 'essay') {
                    $essayQuestionIds[] = $question['id'];
                }
            }
        }

        // Find applications that the current user hasn't graded yet: everyone with a non-empty
        // answer to this year's essays, minus everyone this host has scored on them. Two queries
        // for the whole list instead of two per applicant
        $answeredApplicantIds = AppAnswer::whereIn('question_id', $essayQuestionIds)
            ->whereNotNull('answer')
            ->where('answer', '!=', '')
            ->distinct()
            ->pluck('applicant_id');

        // Only scores on this year's essays count, so returning applicants are graded again
        $gradedApplicantIds = AppScore::where('scorer_id', auth()->id())
            ->whereIn('question_id', $essayQuestionIds)
            ->distinct()
            ->pluck('applicant_id');

        // Randomly select an ungraded applicant; going through users skips answers whose account is gone
        $randomApplicantUuid = User::whereIn('id', $answeredApplicantIds->diff($gradedApplicantIds))
            ->inRandomOrder()
            ->value('uuid');

        if ($randomApplicantUuid) {
            $this->redirect(static::getUrlForUser($randomApplicantUuid));
            return;
        }
    }
    
    public function loadExistingGrades(): void
    {
        if (!$this->ungradedApplication) {
            return;
        }
        
        $existingScores = AppScore::where('applicant_id', $this->ungradedApplication->id)
            ->where('scorer_id', auth()->id())
            ->pluck('score', 'question_id')
            ->toArray();
            
        $existingComments = AppScore::where('applicant_id', $this->ungradedApplication->id)
            ->where('scorer_id', auth()->id())
            ->pluck('comment', 'question_id')
            ->toArray();
            
        $this->grades = $existingScores;
        $this->comments = $existingComments;
    }
    
    public function getEssayQuestions(): array
    {
        $application = Application::orderBy('year', 'desc')->first();
        
        if (!$application || !$application->form) {
            return [];
        }
        
        $essayQuestions = [];
        foreach ($application->form as $question) {
            if ($question['type'] === 'essay') {
                $essayQuestions[] = $question;
            }
        }
        
        return $essayQuestions;
    }
    
    public function getNonEssayQuestions(): array
    {
        $application = Application::orderBy('year', 'desc')->first();
        
        if (!$application || !$application->form) {
            return [];
        }
        
        $nonEssayQuestions = [];
        foreach ($application->form as $question) {
            if (($question['type'] ?? null) !== 'essay') {
                $nonEssayQuestions[] = $question;
            }
        }
        
        return $nonEssayQuestions;
    }
    
    public function getPreferenceQuestionId(): ?string
    {
        $application = Application::orderBy('year', 'desc')->first();
        if (!$application || !$application->form) {
            return null;
        }
        foreach ($application->form as $question) {
            if (($question['type'] ?? null) === 'preference') {
                return $question['id'] ?? null;
            }
        }
        return null;
    }
    
    public function getCategoriesById(): array
    {
        $application = Application::orderBy('year', 'desc')->first();
        if (!$application) {
            return [];
        }
        $categories = Category::where('year', $application->year)->get();
        $byId = [];
        foreach ($categories as $category) {
            $byId[$category->id] = $category;
        }
        return $byId;
    }
    
    public function getOtherHostScores(): array
    {
        if (!$this->ungradedApplication) {
            return [];
        }
        $scores = AppScore::with('scorer')
            ->where('applicant_id', $this->ungradedApplication->id)
            ->where('scorer_id', '!=', auth()->id())
            ->get();
        $grouped = [];
        foreach ($scores as $score) {
            $qid = (string) $score->question_id;
            if (!isset($grouped[$qid])) {
                $grouped[$qid] = [];
            }
            $grouped[$qid][] = [
                'scorer' => $score->scorer ? ($score->scorer->name ?? $score->scorer->reddit_user ?? ($score->scorer->anilist_id ? 'AniList #' . $score->scorer->anilist_id : '#' . $score->scorer->id)) : 'Unknown',
                'score' => $score->score,
                'comment' => $score->comment,
            ];
        }
        return $grouped;
    }
    
    public function getExistingAnswers(): array
    {
        if (!$this->ungradedApplication) {
            return [];
        }
        
        return AppAnswer::where('applicant_id', $this->ungradedApplication->id)
            ->pluck('answer', 'question_id')
            ->toArray();
    }
    
    public function saveGrades(): void
    {
        if (!$this->ungradedApplication) {
            Notification::make()
                ->title('Grades not saved')
                ->body('No application selected for grading.')
                ->danger()
                ->send();
            return;
        }
        try {
            $validated = $this->validate([
                'comments.*' => ['nullable', 'string', 'max:'.AppScore::COMMENT_MAX_LENGTH],
            ], [
                'comments.*.max' => 'Comments can be at most :max characters.',
            ]);
        } catch (ValidationException $error) {
            Notification::make()
                ->title('Grades not saved')
                ->body('Comments can be at most '.AppScore::COMMENT_MAX_LENGTH.' characters.')
                ->danger()
                ->send();
            throw $error;
        }
        
        foreach ($this->grades as $questionId => $score) {
            if ($score !== null && $score !== '') {
                $comment = $validated['comments'][$questionId] ?? '';
                AppScore::updateOrCreate(
                    [
                        'applicant_id' => $this->ungradedApplication->id,
                        'scorer_id' => auth()->id(),
                        'question_id' => $questionId,
                    ],
                    [
                        'score' => $score,
                        'comment' => $comment,
                    ]
                );
            }
        }
        
        Notification::make()
            ->title('Success')
            ->body('Grades saved successfully!')
            ->success()
            ->send();
            
        // Redirect to the general grading page to find the next ungraded user
        $this->redirect(static::getUrl());
    }
    
    public function refreshApplications(): void
    {
        $this->redirect(static::getUrl());
    }
    
    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')
                ->label('Refresh')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->action('refreshApplications'),
            Action::make('save')
                ->label('Save Grades')
                ->color('success')
                ->action('saveGrades')
                ->visible(fn() => $this->ungradedApplication !== null),
        ];
    }
}
