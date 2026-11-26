<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Report;

final class ReportBuilder
{
    // percorre os pedidos do período e grava o CSV no storage; com
    // os clientes grandes, passa de um minuto
    public function build(Report $report): string
    {
        // ...
        return "reports/{$report->id}.csv";
    }
}
