<?php

namespace App\Http\Controllers;

use App\Services\ResultService;
use Inertia\Inertia;

class InertiaController extends Controller
{
    //
    public function test()
    {
        return Inertia::render('InertiaTest', ['username' => 'Jesus']);
    }

    /**
     * Redirect to the Inertia results page for the latest visible year.
     */
    public function latestResults(ResultService $resultservice)
    {
        $isHostOrHigher = auth()->check() && (int) auth()->user()->role >= 2;
        $visibleYears = $isHostOrHigher
            ? $resultservice->getYearList()->pluck('year')->sortDesc()->values()->all()
            : $resultservice->getVisibleYearList();
        $latestYear = $visibleYears[0] ?? null;
        if ($latestYear === null) {
            abort(404);
        }

        return redirect()->route('inertia.results', ['year' => $latestYear]);
    }

    public function results(ResultService $resultservice, int $year)
    {
        $isHostOrHigher = auth()->check() && (int) auth()->user()->role >= 2;
        if (! $isHostOrHigher && ! $resultservice->isYearVisible($year)) {
            abort(404);
        }
        $results = $resultservice->getResults($year)->groupBy('type');

        return Inertia::render('Results/Results',
            ['year' => $year,
                'result' => $results]);
    }

    public function latestAcknowledgements(ResultService $resultservice)
    {
        $isHostOrHigher = auth()->check() && (int) auth()->user()->role >= 2;
        $visibleYears = $isHostOrHigher
            ? $resultservice->getAcknowledgementYearList()->pluck('year')->sortDesc()->values()->all()
            : $resultservice->getVisibleAcknowledgementYearList();
        $latestYear = $visibleYears[0] ?? null;
        if ($latestYear === null) {
            abort(404);
        }

        return redirect()->route('inertia.acknowledgements', ['year' => $latestYear]);
    }

    public function acknowledgements(ResultService $resultservice, int $year)
    {
        $isHostOrHigher = auth()->check() && (int) auth()->user()->role >= 2;
        if (! $isHostOrHigher && ! $resultservice->isYearVisible($year)) {
            abort(404);
        }

        $acknowledgements = $resultservice->getAcknowledgements($year);

        return Inertia::render('Results/Acknowledgements',
            [
                'year' => $year,
                'acknowledgements' => $acknowledgements,
            ]);
    }
}
