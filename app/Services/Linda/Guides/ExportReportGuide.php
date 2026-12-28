<?php

namespace App\Services\Linda\Guides;

final class ExportReportGuide extends LindaGuide
{
    public const PAGE = ['title' => 'Reports', 'parents' => [], 'route' => '/reports', 'needsAnyOf' => ['reports:view'], 'needsAllOf' => []];

    protected const ACTIONS = ['export', 'download', 'generate', 'print', 'create', 'make', 'save', 'iexport', 'magexport', 'idownload', 'magdownload', 'gumawa', 'himo', 'maghimo', 'paghimo'];

    protected const THINGS = ['report', 'ulat', 'report excel', 'report pdf', 'report word', 'report csv', 'excel report', 'pdf report'];

    protected const STEPS = [
        'Click the report you need.',
        'Choose the dates and any other filter.',
        'Click Generate Preview.',
        'Click Export to Excel. For PDF, Word, CSV or Print, click the arrow beside it.',
    ];
}
