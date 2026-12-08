<?php

namespace App\Exceptions;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PermissionDenied extends HttpException
{
    public function __construct(private readonly bool $explicitlyDenied, private readonly ?string $explanation = null)
    {
        parent::__construct(403);
    }

    public function render(Request $request): Response
    {
        $notice = [
            'code' => $this->explicitlyDenied ? 'permission_explicitly_denied' : 'permission_missing',
            'title' => 'Bu işlemi yapamıyorsunuz',
            'message' => $this->explanation ?? ($this->explicitlyDenied
                ? 'Yetki profillerinizden biri bu işlemi açıkça yasaklıyor. Bu yasak, diğer profillerden verilen izinlere göre önceliklidir.'
                : 'Yetki profilleriniz bu işlem için izin vermiyor.'),
            'resolution' => 'İşlemin adını ve bu uyarıyı yöneticinize bildirin. Yöneticiniz yetki profillerinizi gözden geçirebilir veya işlemi yetkili bir kişiye yönlendirebilir.',
        ];

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json($notice, 403);
        }

        return response()->view('errors.permission-denied', ['notice' => $notice], 403);
    }
}
