<?php

namespace App\Support;

use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExpenseDocuments
{
    /** @template T
     * @param  Closure(?array): T  $record
     * @return T
     */
    public function withUpload(?UploadedFile $upload, Closure $record): mixed
    {
        if ($upload === null) {
            return $record(null);
        }
        $mime = $upload->getMimeType();
        $extension = match ($mime) {
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => throw ValidationException::withMessages(['document' => 'Belge PDF, JPEG veya PNG olmalıdır.']),
        };
        $digest = hash_file('sha256', $upload->getPathname());
        if ($digest === false) {
            throw ValidationException::withMessages(['document' => 'Belge okunamadı. Dosyayı yeniden seçin.']);
        }
        $base = pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME);
        $base = trim(preg_replace('/[^\p{L}\p{N} _-]/u', '_', $base) ?? '', ' _-');
        $name = (Str::substr($base, 0, 130) ?: 'belge').'.'.$extension;
        $directory = 'expense-documents';
        $filename = (string) Str::uuid();
        $disk = Storage::disk('local');
        $path = $disk->putFileAs($directory, $upload, $filename);
        if ($path === false) {
            throw ValidationException::withMessages(['document' => 'Belge kaydedilemedi. Tekrar deneyin veya yöneticinize bildirin.']);
        }

        try {
            return $record(['path' => $path, 'name' => $name, 'mime' => $mime, 'digest' => $digest]);
        } finally {
            if (! DB::table('expense_documents')->where('path', $path)->exists()) {
                $disk->delete($path);
            }
        }
    }

    public function download(?int $id): StreamedResponse
    {
        abort_if($id === null, 404);
        $document = DB::table('expense_documents')->where('id', $id)->first();
        $disk = Storage::disk('local');
        abort_if($document === null || ! $disk->exists($document->path), 404);

        return $disk->download($document->path, $document->name, [
            'Content-Type' => $document->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
