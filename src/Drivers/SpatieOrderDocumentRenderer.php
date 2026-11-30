<?php

declare(strict_types=1);

namespace AIArmada\Orders\Drivers;

use AIArmada\Orders\Runtime\OrderDocumentRenderer;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Facades\View;
use InvalidArgumentException;
use Spatie\Browsershot\Browsershot;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\PdfBuilder;
use Symfony\Component\HttpFoundation\Response;

final readonly class SpatieOrderDocumentRenderer implements OrderDocumentRenderer
{
    public function save(string $view, string $filename, array $data, string $path): string
    {
        $this->build($view, $filename . '.pdf', $data)->save($path);

        return $path;
    }

    public function download(string $view, string $filename, array $data): Responsable | Response
    {
        if (! View::exists($view)) {
            throw new InvalidArgumentException("Order document view [{$view}] does not exist.");
        }

        /** @var view-string $view */
        if (! is_file(base_path('node_modules/puppeteer/package.json'))) {
            return response()->streamDownload(static function () use ($view, $data): void {
                echo View::make($view, $data)->render();
            }, $filename . '.html', ['Content-Type' => 'text/html; charset=UTF-8']);
        }

        return $this->build($view, $filename . '.pdf', $data)->download();
    }

    /** @param array<string, mixed> $data */
    private function build(string $view, string $filename, array $data): PdfBuilder
    {
        $pdf = Pdf::view($view, $data)
            ->format('a4')
            ->margins(15, 15, 15, 15)
            ->name($filename);

        $nodeModulePath = base_path('node_modules');

        if (is_dir($nodeModulePath)) {
            $pdf->withBrowsershot(static function (Browsershot $browsershot) use ($nodeModulePath): void {
                $browsershot
                    ->setNodeModulePath($nodeModulePath)
                    ->setEnvironmentOptions(['NODE_PATH' => $nodeModulePath])
                    ->timeout(30);
            });
        }

        return $pdf;
    }
}
