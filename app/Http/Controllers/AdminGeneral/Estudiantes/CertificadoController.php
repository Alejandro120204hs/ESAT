<?php

namespace App\Http\Controllers\AdminGeneral\Estudiantes;

use App\Http\Controllers\Controller;
use App\Models\Academico\Certificado;
use App\Services\Academico\CertificadoService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Panel del Admin › Estudiantes: descargar el diploma de grado de cualquier sede (03-12-2026). Se sube al entrar a la sede. */
class CertificadoController extends Controller
{
    public function archivo(Certificado $certificado, CertificadoService $certificados): StreamedResponse
    {
        return $certificados->descargar($certificado);
    }
}
