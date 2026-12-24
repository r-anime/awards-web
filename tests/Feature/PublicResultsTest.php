<?php

namespace Tests\Feature;

use App\Models\Acknowledgement;
use App\Models\Category;
use App\Models\CategoryInfo;
use App\Models\Entry;
use App\Models\HonorableMention;
use App\Models\Option;
use App\Models\Result;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PublicResultsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_latest_results_redirect_to_the_newest_year(): void
    {
        $this->publishResults(2023);
        $this->publishResults(2024);

        $this->get('/results')->assertRedirect(route('inertia.results', ['year' => 2024]));
    }

    public function test_latest_results_are_not_found_without_any_results(): void
    {
        $this->get('/results')->assertNotFound();
    }

    public function test_results_are_grouped_by_category_type_and_ranked(): void
    {
        $animation = $this->publishResults(2024, 'Best Animation', 'production', 2);
        $action = $this->publishResults(2024, 'Best Action', 'genre', 1);
        CategoryInfo::create(['category_id' => $action->id, 'description' => 'Things exploding', 'sotc_blurb' => null]);
        $this->createResult($action, 'Runner Up', juryRank: 2);
        HonorableMention::create(['name' => 'Close Call', 'year' => 2024, 'category_id' => $action->id, 'writeup' => 'Nearly made it']);
        $this->publishResults(2023, 'Best Action', 'genre', 1);

        $this->get('/results/2024')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Results/Results')
                ->where('year', 2024)
                ->has('result', 2)
                ->has('result.genre', 1)
                ->where('result.genre.0.name', 'Best Action')
                ->where('result.genre.0.info.description', 'Things exploding')
                ->where('result.genre.0.results.0.name', 'Winner')
                ->where('result.genre.0.results.1.name', 'Runner Up')
                ->where('result.genre.0.honorablementions.0.name', 'Close Call')
                ->has('result.production', 1)
                ->where('result.production.0.id', $animation->id)
            );
    }

    public function test_results_include_the_entrys_parents(): void
    {
        $category = $this->category(2024, 'Best Voice Acting', 'production', 1);
        $anime = Entry::create(['type' => 'anime', 'name' => 'Some Show', 'year' => 2024]);
        $character = Entry::create(['type' => 'char', 'name' => 'Some Character', 'year' => 2024, 'parent_id' => $anime->id]);
        $actor = Entry::create(['type' => 'va', 'name' => 'Some Actor', 'year' => 2024, 'parent_id' => $character->id]);
        $this->createResult($category, 'Some Actor', entry: $actor);

        $this->get('/results/2024')
            ->assertInertia(fn (Assert $page) => $page
                ->where('result.production.0.results.0.entry.name', 'Some Actor')
                ->where('result.production.0.results.0.entry.parent.name', 'Some Character')
                ->where('result.production.0.results.0.entry.parent.parent.name', 'Some Show')
            );
    }

    public function test_a_year_without_results_renders_an_empty_page(): void
    {
        $this->publishResults(2024);

        $this->get('/results/1999')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Results/Results')
                ->where('year', 1999)
                ->where('result', [])
            );
    }

    public function test_the_year_before_the_display_date_is_hidden_until_then(): void
    {
        $displayAt = now()->addMonth();
        $hiddenYear = $displayAt->year - 1;
        Option::set('results_display_date', $displayAt->format('Y-m-d H:i:s'));
        $this->publishResults($hiddenYear - 1);
        $this->publishResults($hiddenYear);

        $this->get("/results/{$hiddenYear}")->assertNotFound();
        $this->get('/results')->assertRedirect(route('inertia.results', ['year' => $hiddenYear - 1]));
        $this->get('/results/'.($hiddenYear - 1))->assertOk();

        $this->actingAs(User::factory()->create(['role' => 1]));
        $this->get("/results/{$hiddenYear}")->assertNotFound();
    }

    public function test_hosts_can_see_hidden_results_early(): void
    {
        $displayAt = now()->addMonth();
        $hiddenYear = $displayAt->year - 1;
        Option::set('results_display_date', $displayAt->format('Y-m-d H:i:s'));
        $this->publishResults($hiddenYear - 1);
        $this->publishResults($hiddenYear);

        $this->actingAs(User::factory()->create(['role' => 2]));

        $this->get("/results/{$hiddenYear}")->assertOk();
        $this->get('/results')->assertRedirect(route('inertia.results', ['year' => $hiddenYear]));
    }

    public function test_hidden_results_are_shown_once_the_display_date_passes(): void
    {
        $displayAt = now()->subMinute();
        $year = $displayAt->year - 1;
        Option::set('results_display_date', $displayAt->format('Y-m-d H:i:s'));
        $this->publishResults($year);

        $this->get("/results/{$year}")->assertOk();
        $this->get('/results')->assertRedirect(route('inertia.results', ['year' => $year]));
    }

    public function test_only_the_year_before_the_display_date_is_hidden(): void
    {
        $displayAt = now()->addMonth();
        Option::set('results_display_date', $displayAt->format('Y-m-d H:i:s'));
        $this->publishResults($displayAt->year - 2);
        $this->publishResults($displayAt->year);

        $this->get('/results/'.($displayAt->year - 2))->assertOk();
        $this->get("/results/{$displayAt->year}")->assertOk();
    }

    public function test_results_year_must_be_a_number(): void
    {
        $this->get('/results/latest')->assertNotFound();
    }

    public function test_latest_acknowledgements_redirect_to_the_newest_year(): void
    {
        $this->acknowledgement(2023, 'Older');
        $this->acknowledgement(2024, 'Newer');

        $this->get('/acknowledgements')->assertRedirect(route('inertia.acknowledgements', ['year' => 2024]));
    }

    public function test_latest_acknowledgements_are_not_found_without_any(): void
    {
        $this->get('/acknowledgements')->assertNotFound();
    }

    public function test_acknowledgements_for_a_year_are_listed_in_order(): void
    {
        $this->acknowledgement(2024, 'Second', 2);
        $this->acknowledgement(2024, 'First', 1);
        $this->acknowledgement(2023, 'Other year', 0);

        $this->get('/acknowledgements/2024')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Results/Acknowledgements')
                ->where('year', 2024)
                ->has('acknowledgements', 2)
                ->where('acknowledgements.0.title', 'First')
                ->where('acknowledgements.0.content.english', 'Thank you for First')
                ->where('acknowledgements.1.title', 'Second')
            );
    }

    public function test_a_year_without_acknowledgements_renders_an_empty_list(): void
    {
        $this->get('/acknowledgements/1999')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('acknowledgements', []));
    }

    public function test_acknowledgements_are_hidden_with_their_years_results(): void
    {
        $displayAt = now()->addMonth();
        $hiddenYear = $displayAt->year - 1;
        Option::set('results_display_date', $displayAt->format('Y-m-d H:i:s'));
        $this->acknowledgement($hiddenYear - 1, 'Last year');
        $this->acknowledgement($hiddenYear, 'Thank you for Best Animation');

        $this->get("/acknowledgements/{$hiddenYear}")->assertNotFound();
        $this->get('/acknowledgements')->assertRedirect(route('inertia.acknowledgements', ['year' => $hiddenYear - 1]));

        $this->actingAs(User::factory()->create(['role' => 2]));
        $this->get("/acknowledgements/{$hiddenYear}")->assertOk();
    }

    private function publishResults(int $year, string $name = 'Best Animation', string $type = 'production', int $order = 1): Category
    {
        $category = $this->category($year, $name, $type, $order);
        $this->createResult($category, 'Winner');

        return $category;
    }

    private function category(int $year, string $name, string $type, int $order): Category
    {
        return Category::create(['year' => $year, 'name' => $name, 'type' => $type, 'entry_type' => 'anime', 'order' => $order]);
    }

    private function createResult(Category $category, string $name, int $juryRank = 1, ?Entry $entry = null): Result
    {
        $entry ??= Entry::create(['type' => 'anime', 'name' => $name, 'year' => $category->year]);

        return Result::create([
            'year' => $category->year,
            'category_id' => $category->id,
            'name' => $name,
            'image' => 'entry/placeholder.jpg',
            'entry_id' => $entry->id,
            'jury_rank' => $juryRank,
            'public_rank' => 10,
            'description' => 'Writeup',
        ]);
    }

    private function acknowledgement(int $year, string $title, int $order = 0): void
    {
        Acknowledgement::query()->insert([
            'title' => $title,
            'subtitle' => '',
            'content' => json_encode(['english' => "Thank you for {$title}"]),
            'year' => $year,
            'order' => $order,
        ]);
    }
}
