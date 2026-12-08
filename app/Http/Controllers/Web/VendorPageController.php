<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Vendors\Vendors1099Report;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

// Expenses → Vendors: the list, with a year's payments to each for the
// CPA's 1099s (?year=, last year until March, then this year).
class VendorPageController extends Controller
{
    public function index(Request $request): Response
    {
        $report = new Vendors1099Report($this->year($request));

        return Inertia::render('Expenses/Vendors', [
            'year' => $report->year,
            'threshold' => $report->threshold(),
            'vendors' => $report->rows(),
            'unassigned' => $report->unassigned(),
        ]);
    }

    public function csv(Request $request): StreamedResponse
    {
        $report = new Vendors1099Report($this->year($request));
        $rows = $report->csvRows();

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, "1099-vendors-{$report->year}.csv", ['Content-Type' => 'text/csv']);
    }

    // 1099s are about the year just ended, through filing season.
    private function year(Request $request): int
    {
        $default = now()->month <= 3 ? now()->year - 1 : now()->year;
        $year = (int) $request->query('year', $default);

        return $year >= 2000 && $year <= now()->year + 1 ? $year : $default;
    }
}
