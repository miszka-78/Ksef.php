<?php
/**
 * PDF Generator - KSeF 2.0
 * Generates PDF from HTML using Dompdf library
 */
class PdfGenerator {

    /**
     * Generate PDF from HTML content
     */
    public function generateFromHtml($html, $options = []) {
        if (class_exists('Dompdf\\Dompdf')) {
            return $this->generateWithDompdf($html, $options);
        }

        return $this->generatePrintableHtml($html, $options);
    }

    /**
     * Generate PDF using Dompdf
     */
    private function generateWithDompdf($html, $options = []) {
        $dompdf = new \Dompdf\Dompdf([
            'isRemoteEnabled' => false,
            'isHtml5ParserEnabled' => true,
            'defaultFont' => 'DejaVu Sans',
        ]);

        $dompdf->loadHtml($html);
        $dompdf->setPaper($options['paper_size'] ?? 'A4', $options['orientation'] ?? 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }

    /**
     * Fallback: printable HTML
     */
    private function generatePrintableHtml($html, $options = []) {
        $printCss = '@media print { body { margin: 0; padding: 20px; } .no-print { display: none !important; } @page { size: A4; margin: 15mm; } }';

        if (strpos($html, '</head>') !== false) {
            $html = str_replace('</head>', "<style>{$printCss}</style></head>", $html);
        } else {
            $html = "<html><head><style>{$printCss}</style></head><body>{$html}</body></html>";
        }

        return $html;
    }

    /**
     * Output PDF to browser
     */
    public function outputPdf($html, $filename = 'faktura.pdf', $options = []) {
        $pdf = $this->generateFromHtml($html, $options);

        if ($pdf && class_exists('Dompdf\\Dompdf')) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $filename . '"');
            header('Content-Length: ' . strlen($pdf));
            echo $pdf;
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo $pdf;
            echo '<div class="no-print" style="position:fixed;bottom:20px;right:20px;z-index:9999;">';
            echo '<button onclick="window.print()" style="padding:10px 20px;font-size:16px;cursor:pointer;background:#0d6efd;color:#fff;border:none;border-radius:5px;">Drukuj / PDF</button></div>';
        }
    }

    /**
     * Save PDF to file
     */
    public function saveToFile($html, $filepath, $options = []) {
        $pdf = $this->generateFromHtml($html, $options);
        if ($pdf) {
            return file_put_contents($filepath, $pdf) !== false;
        }
        return false;
    }
}
