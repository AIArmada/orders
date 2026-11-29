<?php

declare(strict_types=1);

namespace AIArmada\Orders\Runtime;

use Illuminate\Contracts\Support\Responsable;
use Symfony\Component\HttpFoundation\Response;

interface OrderDocumentRenderer
{
    /** @param array<string, mixed> $data */
    public function save(string $view, string $filename, array $data, string $path): string;

    /** @param array<string, mixed> $data */
    public function download(string $view, string $filename, array $data): Responsable | Response;
}
