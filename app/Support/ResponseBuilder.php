<?php

namespace App\Support;

use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * statusCode/contentType/header/json/body/download/noCache.
 */
class ResponseBuilder
{
    protected int $status = 200;

    /** @var array<string, mixed> */
    protected array $headers = [];

    public function statusCode(int $code): static
    {
        $this->status = $code;

        return $this;
    }

    public function contentType(string $type): static
    {
        $this->headers['Content-Type'] = $type;

        return $this;
    }

    public function header(string $name, mixed $value): static
    {
        $this->headers[$name] = $value;

        return $this;
    }

    public function noCache(): static
    {
        $this->headers['Cache-Control'] = 'no-store, no-cache, must-revalidate';

        return $this;
    }

    /** @return JsonResponse */
    public function json(mixed $data)
    {
        return response()->json($data, $this->status, $this->headers);
    }

    /**
     * @param  array<string, mixed>|string|View|null  $body
     * @return Response
     */
    public function body(array|string|View|null $body)
    {
        return response($body, $this->status, $this->headers);
    }

    public function download(string $path, ?string $name = null): BinaryFileResponse
    {
        return response()->download($path, $name);
    }

    public function redirect(string $uri): RedirectResponse
    {
        return redirect()->to($uri);
    }
}
