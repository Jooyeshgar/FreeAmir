<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;

class RevisionController extends Controller
{
    public function __invoke(): Response
    {
        $revisionPath = base_path('REVISION');

        abort_unless(File::isFile($revisionPath), 404, headers: ['Cache-Control' => 'no-store']);

        return response(trim(File::get($revisionPath)), 200, [
            'Content-Type' => 'text/plain',
            'Cache-Control' => 'no-store',
        ]);
    }
}
