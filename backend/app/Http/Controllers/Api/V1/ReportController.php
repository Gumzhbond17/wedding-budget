<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\ReportRequest;
use App\Http\Resources\ReportResource;
use App\Models\Wedding;
use App\Services\FinancialReportService;
use App\Services\RecordsCsvExporter;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Revenue and expense report of actual money over an optional period, as JSON or CSV.
 */
class ReportController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:view,wedding'),
        ];
    }

    public function show(ReportRequest $request, Wedding $wedding, FinancialReportService $reports): ReportResource
    {
        return ReportResource::make($reports->build($wedding, $request->dateFrom(), $request->dateTo()));
    }

    public function export(ReportRequest $request, Wedding $wedding, FinancialReportService $reports, RecordsCsvExporter $exporter): StreamedResponse
    {
        return $exporter->report($wedding, $reports->build($wedding, $request->dateFrom(), $request->dateTo()));
    }
}
