<?php

namespace App\Services\Billing;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;

class BillingPdf
{
    public function download(string $html, string $filename): Response
    {
        $pdf = new Dompdf(new Options([
            'defaultFont' => 'DejaVu Sans',
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'tempDir' => sys_get_temp_dir(),
        ]));
        $pdf->setPaper('a4');
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->render();

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
