<?php

namespace App\Http\Controllers;

use App\Analytics\PdfCreated;
use App\Services\Pdf\PdfHtml;
use Beganovich\Snappdf\Snappdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Turbo124\Beacon\Facades\LightLogs;

class Controller extends BaseController
{
    public function pdf(Request $request, Snappdf $renderer, PdfHtml $document): Response
    {
        $input = $request->validate(['html' => ['required', 'string']]);
        $renderer->clearChromiumArgument('--ignore-certificate-errors')
            ->setHtml($document->prepare($input['html']));

        $metric = new PdfCreated();
        $metric->string_metric5 = 'license';
        $metric->int_metric1 = 1;
        LightLogs::create($metric)->queue();

        if ($path = config('services.snappdf.path')) {
            $renderer->setChromiumPath($path);
        }

        $pdf = $renderer->generate();
        if ($pdf === null || !str_starts_with($pdf, '%PDF-')) {
            throw new RuntimeException('Chromium did not produce a PDF.');
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="ninja.pdf"',
        ]);
    }

    public function version(): Response
    {
        $version = Cache::get('version');

        if (!$version || strlen($version) <= 1) {
            $version = trim(file_get_contents('https://raw.githubusercontent.com/invoiceninja/invoiceninja/v5-develop/VERSION.txt'));
            Cache::forever('version', $version);
        }

        return response($version)
                        ->header('Access-Control-Allow-Origin', '*')  // Allow all origins or specify one
                        ->header('Content-Type', 'text/plain');

    }
}
