<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CareRequestDocument;
use App\Models\ProfessionalDocument;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves private documents. The signed link names the user it was created for,
 * whose permission is checked again here.
 */
class DocumentFileController extends Controller
{
    public function professional(Request $request, ProfessionalDocument $document): StreamedResponse
    {
        return $this->serve($request, $document);
    }

    public function careRequest(Request $request, CareRequestDocument $document): StreamedResponse
    {
        return $this->serve($request, $document);
    }

    private function serve(Request $request, ProfessionalDocument|CareRequestDocument $document): StreamedResponse
    {
        $viewer = User::find($request->integer('viewer'));

        abort_unless($viewer !== null && $document->isViewableBy($viewer), 403, 'Accès refusé à ce document.');

        return $document->fileResponse();
    }
}
