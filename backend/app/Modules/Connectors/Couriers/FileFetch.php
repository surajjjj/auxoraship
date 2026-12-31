<?php

namespace App\Modules\Connectors\Couriers;

use App\Modules\Connectors\Result;
use App\Support\SafeUrl;
use Illuminate\Support\Facades\Http;

final class FileFetch
{
    /** Downloads a label from the address a courier returned, and accepts it only when it is a PDF or PNG. */
    public static function pdf(string $url, ?string $requestId): Result
    {
        try {
            SafeUrl::check($url);
            $r = Http::withOptions(['curl' => SafeUrl::curlOptions($url), 'allow_redirects' => false])->timeout(30)->get($url);
        } catch (\Throwable) {
            return Result::refused('label_download', 'The courier made a label, but it could not be downloaded.', $requestId);
        }

        return self::accept($r->body(), $requestId);
    }

    public static function accept(string $bytes, ?string $requestId): Result
    {
        $mime = str_starts_with($bytes, '%PDF') ? 'application/pdf' : (str_starts_with($bytes, "\x89PNG") ? 'image/png' : null);

        return $mime ? Result::ok(['content' => $bytes, 'mime' => $mime], $requestId) : Result::refused('bad_label', 'The courier did not return a PDF or PNG label.', $requestId);
    }
}
