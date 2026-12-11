<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PortfolioReportFields;
use App\Services\PublicPortfolioService;
use App\Services\SupportCaseSubmissionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class PortfolioReportController extends Controller
{
    public function store(
        Request $request,
        string $slug,
        PublicPortfolioService $portfolios,
        SupportCaseSubmissionService $submissions
    ): RedirectResponse {
        abort_unless($portfolios->find($slug, 1, 1), 404);
        $validated = $request->validate(PortfolioReportFields::rules());
        $submissions->reportPublicPortfolio($slug, $validated, $request->ip(), $request->userAgent());

        return redirect()->route('portfolio.public', $slug)->with('portfolio_report_sent', true);
    }
}
