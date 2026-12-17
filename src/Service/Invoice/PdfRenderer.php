<?php

declare(strict_types=1);

namespace App\Service\Invoice;

use Dompdf\Dompdf;
use Dompdf\Options;

/** Rendu PDF des pièces comptables (factures, avoirs), avec les mêmes options pour toutes. */
final readonly class PdfRenderer
{
    public function render(string $html): string
    {
        $options = new Options();
        // Aucune ressource distante : le PDF ne déclenche aucune requête sortante
        $options->setIsRemoteEnabled(false);
        $options->setDefaultFont('DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
